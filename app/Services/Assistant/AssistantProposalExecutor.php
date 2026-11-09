<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class AssistantProposalExecutor
{
    public function __construct(private AssistantActorResolver $actors, private AssistantActionRegistry $actions) {}

    public function execute(string $proposalId): void
    {
        $proposal = DB::table('atlas_ai_proposals')->where('id', $proposalId)->first();
        if (! $proposal) {
            return;
        }
        $this->actors->assertProposalContext($proposal);
        try {
            DB::transaction(function () use ($proposalId): void {
                $proposal = DB::table('atlas_ai_proposals')->where('id', $proposalId)->lockForUpdate()->first();
                if (! $proposal || in_array($proposal->status, ['SUCCEEDED', 'FAILED', 'REJECTED'], true)) {
                    return;
                }
                $this->actors->assertProposalContext($proposal);
                if ($proposal->status !== 'APPROVED' || now()->greaterThan($proposal->expires_at)) {
                    throw new RuntimeException('Proposal is not approved or has expired.');
                }
                $approval = DB::table('atlas_ai_approvals')->where('proposal_id', $proposalId)->where('decision', 'APPROVED')
                    ->where('revision', $proposal->revision)->where('content_hash', $proposal->content_hash)->orderByDesc('created_at')->first();
                if (! $approval) {
                    throw new RuntimeException('Approval does not match the current proposal revision.');
                }
                $arguments = json_decode($proposal->arguments, true, 32, JSON_THROW_ON_ERROR);
                $fingerprint = json_decode($proposal->target_fingerprint ?: '[]', true, 32, JSON_THROW_ON_ERROR);
                $executable = ['action_name' => $proposal->action_name, 'schema_version' => (int) $proposal->schema_version,
                    'arguments' => $arguments, 'target_fingerprint' => $fingerprint];
                if (! hash_equals($proposal->content_hash, CanonicalProposal::hash($executable))) {
                    throw new RuntimeException('Proposal content has changed since approval.');
                }
                $requester = $this->actors->resolve($proposal->requesting_user_id, $proposal->account_book_id);
                $approver = $this->actors->resolve($approval->approver_user_id, $proposal->account_book_id);
                if (! $approver->allowsPermission('assistant.proposals.approve')) {
                    throw new RuntimeException('The approver no longer has permission to approve assistant proposals.');
                }
                $action = $this->actions->get($proposal->action_name);
                if (in_array($proposal->action_name, ['leave.apply.v1', 'leave.decide.v1', 'claim.apply.v1', 'claim.decide.v1'], true)) {
                    if ($approval->approver_user_id !== $proposal->requesting_user_id) {
                        throw new RuntimeException('HR confirmation must belong to the requesting user.');
                    }
                    $isClaim = str_starts_with($proposal->action_name, 'claim.');
                    $table = $isClaim ? 'AtlasHrClaim' : 'AtlasHrLeaveRequest';
                    $employeeId = str_ends_with($proposal->action_name, '.apply.v1') ? $arguments['employeeId']
                        : DB::table($table)->where('accountBookId', $proposal->account_book_id)->where('id', $arguments['requestId'])->value('employeeId');
                    DB::table('AtlasEmployee')->where('accountBookId', $proposal->account_book_id)->where('id', $employeeId)->lockForUpdate()->first();
                    if (str_ends_with($proposal->action_name, '.decide.v1')) {
                        DB::table($table)->where('accountBookId', $proposal->account_book_id)->where('id', $arguments['requestId'])->lockForUpdate()->first();
                    }
                    DB::table('AtlasHrSetting')->where('accountBookId', $proposal->account_book_id)->whereIn('key', $isClaim ? ['claims-general', 'claims-approval', 'claims-custom-fields'] : ['leave-approval', 'leave-policies', 'leave-general'])->lockForUpdate()->get();
                }
                if (in_array($proposal->action_name, ['payroll.period.open.v1', 'payroll.line.save.v1'], true)) {
                    if ($approval->approver_user_id !== $proposal->requesting_user_id) {
                        throw new RuntimeException('Payroll confirmation must belong to the requesting user.');
                    }
                    $runQuery = DB::table('AtlasPayrollRun')->where('accountBookId', $proposal->account_book_id);
                    if ($proposal->action_name === 'payroll.period.open.v1') {
                        $runQuery->where('year', $arguments['year'])->where('month', $arguments['month']);
                    } else {
                        $runQuery->where('id', $arguments['runId']);
                    }
                    $runQuery->lockForUpdate()->first();
                    if ($proposal->action_name === 'payroll.line.save.v1') {
                        DB::table('AtlasEmployee')->where('accountBookId', $proposal->account_book_id)
                            ->where('id', $arguments['employeeId'])->lockForUpdate()->first();
                        DB::table('AtlasPayrollLine')->where('payrollRunId', $arguments['runId'])
                            ->where('employeeId', $arguments['employeeId'])->lockForUpdate()->first();
                    }
                }
                if ($proposal->action_name === 'booking.update_quote.v1') {
                    DB::table('TravelBooking')->where('accountBookId', $proposal->account_book_id)
                        ->where('id', $arguments['bookingId'])->lockForUpdate()->first();
                }
                $action->authorize($requester, $arguments);
                $executionActor = in_array($proposal->action_name, ['leave.decide.v1', 'claim.decide.v1'], true) ? $approver : $requester;
                $action->authorize($executionActor, $arguments);
                $validated = $action->validate($executionActor, $arguments, $proposal->message_id);
                if (($validated['_missing_fields'] ?? []) !== []) {
                    throw new RuntimeException('Required information changed or is no longer available.');
                }
                $clean = array_diff_key($validated, array_flip(['_missing_fields', '_candidate_selections', '_warnings']));
                if (CanonicalProposal::hash($clean) !== CanonicalProposal::hash($arguments)) {
                    throw new RuntimeException('Proposal arguments are stale; prepare and review a new proposal.');
                }
                $currentFingerprint = $action->fingerprint($executionActor, $arguments);
                if (CanonicalProposal::hash($currentFingerprint) !== CanonicalProposal::hash($fingerprint)) {
                    throw new RuntimeException('A target record changed after review; prepare and review a new proposal.');
                }
                $existing = DB::table('atlas_ai_executions')->where('proposal_id', $proposalId)->first();
                if ($existing?->status === 'SUCCEEDED') {
                    DB::table('atlas_ai_proposals')->where('id', $proposalId)->update(['status' => 'SUCCEEDED', 'updated_at' => now()]);
                    if ($proposal->task_id) {
                        DB::table('atlas_ai_tasks')->where('id', $proposal->task_id)->update(['status' => 'COMPLETED', 'completed_at' => now(), 'updated_at' => now()]);
                    }

                    return;
                }
                $now = now();
                DB::table('atlas_ai_proposals')->where('id', $proposalId)->update(['status' => 'EXECUTING', 'updated_at' => $now]);
                $result = $action->execute($executionActor, $arguments, $proposal->idempotency_key);
                if (! isset($result['reference']) && ! isset($result['booking_reference']) && is_string($result['booking_id'] ?? null)) {
                    $result['reference'] = DB::table('TravelBooking')->where('accountBookId', $proposal->account_book_id)
                        ->where('id', $result['booking_id'])->value('reference');
                }
                $partial = ! empty($result['invoice_error']);
                $status = $partial ? 'PARTIAL' : 'SUCCEEDED';
                DB::table('atlas_ai_executions')->insert([
                    'id' => (string) Str::uuid(), 'proposal_id' => $proposalId, 'account_book_id' => $proposal->account_book_id,
                    'executing_user_id' => $executionActor->user->id, 'status' => $status, 'result' => json_encode($result),
                    'affected_record_ids' => json_encode($this->affectedIds($result)), 'failure_code' => $partial ? 'finance_sync_attention' : null,
                    'started_at' => $now, 'finished_at' => now(), 'created_at' => $now, 'updated_at' => now(),
                ]);
                DB::table('atlas_ai_proposals')->where('id', $proposalId)->update(['status' => $partial ? 'FAILED' : 'SUCCEEDED', 'updated_at' => now()]);
                $sourceMessage = (string) DB::table('atlas_ai_messages')->where('id', $proposal->message_id)->value('content');
                $isMalay = preg_match('/\b(saya|nak|tolong|sila|cuti|tempahan|bayaran|pelanggan|permohonan|tuntutan|gaji|untuk|dengan|sudah|belum)\b/iu', $sourceMessage) === 1;
                $nextStep = $partial
                    ? ['content' => $isMalay ? 'Tempahan telah disahkan, tetapi invois Finance memerlukan perhatian. Mahu saya bantu semak isu invois itu?' : 'The booking is confirmed, but its Finance invoice needs attention. Would you like me to help review the invoice issue?', 'choices' => []]
                    : $this->nextStep($proposal->action_name, $result, $isMalay);
                if ($proposal->task_id) {
                    DB::table('atlas_ai_tasks')->where('id', $proposal->task_id)->update([
                        'status' => $partial ? 'PARTIALLY_COMPLETED' : 'COMPLETED',
                        'result' => json_encode($result), 'next_step' => $nextStep['content'],
                        'pause_reason' => $partial ? 'A connected record needs a manual check.' : null,
                        'completed_at' => now(), 'updated_at' => now(),
                    ]);
                }
                DB::table('atlas_ai_messages')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $proposal->conversation_id,
                    'role' => 'assistant', 'content' => $nextStep['content'],
                    'status' => $partial ? 'FAILED' : 'COMPLETED', 'response_metadata' => json_encode(['proposal_id' => $proposalId, 'task_id' => $proposal->task_id, 'action_name' => $proposal->action_name, 'execution_id' => DB::table('atlas_ai_executions')->where('proposal_id', $proposalId)->value('id'), 'result' => $result, 'follow_up' => $nextStep['choices']]),
                    'created_at' => now(), 'updated_at' => now()]);
            }, 3);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($proposalId, $exception): void {
                $proposal = DB::table('atlas_ai_proposals')->where('id', $proposalId)->lockForUpdate()->first();
                if (! $proposal || $proposal->status === 'SUCCEEDED') {
                    return;
                }
                $this->actors->assertProposalContext($proposal);
                $approval = DB::table('atlas_ai_approvals')->where('proposal_id', $proposalId)->where('decision', 'APPROVED')
                    ->where('revision', $proposal->revision)->where('content_hash', $proposal->content_hash)->orderByDesc('created_at')->first();
                if (! $approval) {
                    return;
                }
                DB::table('atlas_ai_proposals')->where('id', $proposalId)->update(['status' => 'FAILED', 'updated_at' => now()]);
                if ($proposal->task_id) {
                    DB::table('atlas_ai_tasks')->where('id', $proposal->task_id)->update([
                        'status' => 'FAILED', 'pause_reason' => 'Execution failed validation or the saved record changed. Prepare a fresh proposal.',
                        'completed_at' => now(), 'updated_at' => now(),
                    ]);
                }
                if (in_array($proposal->action_name, ['leave.apply.v1', 'leave.decide.v1', 'claim.apply.v1', 'claim.decide.v1', 'payroll.period.open.v1', 'payroll.line.save.v1'], true)) {
                    $message = $exception instanceof ValidationException
                        ? (string) collect($exception->errors())->flatten()->first()
                        : 'The action could not be completed. Your access or the payroll or HR record may have changed. Please prepare a new proposal.';
                    DB::table('atlas_ai_messages')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $proposal->conversation_id,
                        'role' => 'assistant', 'content' => mb_substr($message, 0, 1000), 'status' => 'FAILED',
                        'response_metadata' => json_encode(['proposal_id' => $proposalId, 'action_name' => $proposal->action_name]),
                        'created_at' => now(), 'updated_at' => now()]);
                }
                DB::table('atlas_ai_executions')->updateOrInsert(['proposal_id' => $proposalId], [
                    'id' => (string) Str::uuid(), 'account_book_id' => $proposal->account_book_id, 'executing_user_id' => $approval->approver_user_id,
                    'status' => 'FAILED', 'result' => json_encode(['message' => 'The action could not be completed safely.']),
                    'failure_code' => class_basename($exception), 'started_at' => now(), 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                if (! in_array($proposal->action_name, ['leave.apply.v1', 'leave.decide.v1', 'claim.apply.v1', 'claim.decide.v1', 'payroll.period.open.v1', 'payroll.line.save.v1'], true)) {
                    DB::table('atlas_ai_messages')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $proposal->conversation_id,
                        'role' => 'assistant', 'content' => 'The approved action could not be completed. No success was recorded; review the Atlas records before retrying.',
                        'status' => 'FAILED', 'response_metadata' => json_encode(['proposal_id' => $proposalId]), 'created_at' => now(), 'updated_at' => now()]);
                }
            });
        }
    }

    private function affectedIds(array $result): array
    {
        return array_values(array_filter($result, fn ($value, $key): bool => str_ends_with((string) $key, '_id') && is_string($value), ARRAY_FILTER_USE_BOTH));
    }

    /** @return array{content: string, choices: list<array{label: string, prompt?: string, url?: string}>} */
    private function nextStep(string $action, array $result, bool $isMalay): array
    {
        $reference = (string) ($result['reference'] ?? $result['booking_reference'] ?? '');
        $bookingId = (string) ($result['booking_id'] ?? '');

        return match ($action) {
            'package.create.v1', 'package.update.v1' => [
                'content' => $isMalay ? 'Pakej perjalanan telah disimpan. Mahu buka pakej ini untuk menambah jadual perjalanan?' : 'The travel package has been saved. Would you like to open it to add itinerary details?',
                'choices' => isset($result['packageId']) ? [['label' => $isMalay ? 'Buka jadual perjalanan' : 'Open itinerary',
                    'url' => route('packages.details', ['id' => $result['packageId']], false)]] : [],
            ],
            'package.itinerary.save.v1' => [
                'content' => $isMalay ? 'Butiran hari jadual perjalanan telah disimpan. Mahu tambah atau kemas kini hari lain?' : 'The itinerary day has been saved. Would you like to add or update another day?',
                'choices' => isset($result['packageId']) ? [['label' => $isMalay ? 'Buka jadual perjalanan' : 'Open itinerary',
                    'url' => route('packages.details', ['id' => $result['packageId']], false)]] : [],
            ],
            'travel.enquiry.save.v1' => [
                'content' => ($isMalay ? 'Pertanyaan pelanggan ' : 'Enquiry for ').($result['customerName'] ?? '').' ('.($result['reference'] ?? '').') telah disimpan. Mahu sediakan sebut harga daripada maklumat ini?',
                'choices' => array_values(array_filter([
                    ! empty($result['reference']) ? ['label' => $isMalay ? 'Sediakan sebut harga' : 'Prepare quotation',
                        'prompt' => ($isMalay ? 'Sediakan sebut harga daripada pertanyaan ' : 'Prepare a quotation from enquiry ').$result['reference']] : null,
                    ['label' => $isMalay ? 'Buka pertanyaan' : 'Open enquiry', 'url' => route('resources.index', ['module' => 'travel', 'resource' => 'enquiries'], false)],
                ])),
            ],
            'travel.traveller.save.v1' => [
                'content' => $isMalay ? 'Maklumat pengembara telah disimpan. Mahu saya cari tempahan atau pertanyaan berkaitan?' : 'The traveller record has been saved. Would you like me to look for related bookings or enquiries?',
                'choices' => [['label' => $isMalay ? 'Cari rekod pengembara' : 'Find traveller records', 'prompt' => ($isMalay ? 'Cari pengembara ' : 'Find traveller ').($result['travelerName'] ?? '')]],
            ],
            'booking.create_quote.v1' => [
                'content' => $isMalay ? 'Sebut harga telah disimpan. Mahu saya sediakan pautan WhatsApp untuk pelanggan, atau anda mahu semak tempahan dahulu?' : 'The quotation is saved. Would you like me to prepare its WhatsApp link for the customer, or review the booking first?',
                'choices' => array_values(array_filter([
                    ['label' => $isMalay ? 'Kongsi melalui WhatsApp' : 'Share on WhatsApp', 'prompt' => ($isMalay ? 'Hantar sebut harga tempahan ' : 'Share the quotation for booking ').$reference.' on WhatsApp'],
                    $bookingId !== '' ? ['label' => $isMalay ? 'Semak tempahan' : 'Review booking', 'url' => route('bookings.edit', ['id' => $bookingId], false)] : null,
                    ['label' => $isMalay ? 'Selesai buat masa ini' : 'Finish for now'],
                ])),
            ],
            'booking.update_quote.v1' => [
                'content' => $isMalay ? 'Pindaan sebut harga telah disimpan. Pelanggan perlu menyemak dan menerima versi baharu sebelum tempahan boleh disahkan. Mahu saya sediakan pautan penerimaan baharu?' : 'The quotation amendment is saved. The customer must review and accept the new version before the booking can be confirmed. Would you like me to prepare a fresh acceptance link?',
                'choices' => array_values(array_filter([
                    $reference !== '' ? ['label' => $isMalay ? 'Sediakan pautan baharu' : 'Prepare new acceptance link', 'prompt' => ($isMalay ? 'Sediakan pautan penerimaan sebut harga ' : 'Prepare a new acceptance link for quotation ').$reference] : null,
                    $bookingId !== '' ? ['label' => $isMalay ? 'Semak tempahan' : 'Review booking', 'url' => route('bookings.edit', ['id' => $bookingId], false)] : null,
                ])),
            ],
            'booking.confirm.v1' => [
                'content' => $isMalay ? 'Tempahan telah disahkan. Mahu saya sediakan langkah seterusnya untuk penumpang atau bayaran yang diterima?' : 'The booking is confirmed. Would you like to continue with passenger details or record a payment received?',
                'choices' => array_values(array_filter([
                    $bookingId !== '' ? ['label' => $isMalay ? 'Buka penumpang' : 'Open passengers', 'url' => route('bookings.passengers', ['bookingId' => $bookingId], false)] : null,
                    ['label' => $isMalay ? 'Rekod bayaran diterima' : 'Record payment received', 'prompt' => ($isMalay ? 'Rekod bayaran diterima untuk tempahan ' : 'Record a payment received for booking ').$reference],
                    ['label' => $isMalay ? 'Selesai buat masa ini' : 'Finish for now'],
                ])),
            ],
            'booking.share_quote_whatsapp.v1' => $this->quoteDeliveryNextStep($result, $reference, $isMalay),
            'payment.record_receipt.v1' => [
                'content' => $isMalay ? 'Bayaran telah direkodkan. Mahu saya semak baki invois terkini atau tempahan lain yang memerlukan perhatian?' : 'The payment is recorded. Would you like me to check the updated invoice balance or other items needing attention?',
                'choices' => [
                    ['label' => $isMalay ? 'Semak invois tertunggak' : 'Check outstanding invoices', 'prompt' => $isMalay ? 'Tunjukkan invois tertunggak' : 'Show outstanding invoices'],
                    ['label' => $isMalay ? 'Semak kerja tertangguh' : 'Check pending work', 'prompt' => $isMalay ? 'Apa lagi yang memerlukan perhatian saya?' : 'What else needs my attention?'],
                ],
            ],
            'payment.allocate_deposit.v1' => [
                'content' => $isMalay ? 'Deposit telah digunakan untuk mengurangkan baki invois dan catatan Finance telah direkodkan. Mahu saya semak baki terkini atau resit lain?' : 'The deposit was applied to the invoice and the Finance journal was posted. Would you like me to check the remaining balance or another receipt?',
                'choices' => [['label' => $isMalay ? 'Semak invois tertunggak' : 'Check outstanding invoices', 'prompt' => $isMalay ? 'Tunjukkan invois tertunggak' : 'Show outstanding invoices']],
            ],
            'claim.apply.v1' => ['content' => $isMalay ? 'Tuntutan telah dihantar.' : 'Claim submitted.', 'choices' => []],
            'payroll.period.open.v1' => ['content' => $isMalay ? 'Tempoh gaji telah dibuka.' : 'Payroll period opened.',
                'choices' => [['label' => $isMalay ? 'Buka tempoh gaji' : 'Open payroll period', 'url' => $result['url'] ?? route('payroll.index', [], false)]],
            ],
            'payroll.line.save.v1' => ['content' => $isMalay ? 'Angka gaji pekerja telah disimpan untuk semakan.' : 'Reviewed employee payroll figures saved.',
                'choices' => [['label' => $isMalay ? 'Buka tempoh gaji' : 'Open payroll period', 'url' => $result['url'] ?? route('payroll.index', [], false)]],
            ],
            'claim.decide.v1' => ['content' => match ($result['status'] ?? '') {
                'APPROVED' => $isMalay ? 'Tuntutan diluluskan.' : 'Claim approved.',
                'REJECTED' => $isMalay ? 'Tuntutan ditolak.' : 'Claim rejected.',
                default => $isMalay ? 'Kelulusan direkodkan. Menunggu kelulusan seterusnya.' : 'Approval recorded. Awaiting the next approval step.',
            }, 'choices' => []],
            'leave.apply.v1' => [
                'content' => ($isMalay ? 'Permohonan cuti telah dihantar. ID: ' : 'Leave request created. Request ID: ').($result['leave_request_id'] ?? '').'. Status: '.($result['status'] ?? '').'.',
                'choices' => [
                    ['label' => $isMalay ? 'Semak baki cuti' : 'Check leave balance', 'prompt' => $isMalay ? 'Semak baki cuti saya' : 'Check my leave balance'],
                    ['label' => $isMalay ? 'Semak kerja tertangguh' : 'Check pending work', 'prompt' => $isMalay ? 'Apa lagi yang memerlukan perhatian saya?' : 'What else needs my attention?'],
                ],
            ],
            'leave.decide.v1' => [
                'content' => match ($result['status'] ?? '') {
                    'APPROVED' => $isMalay ? 'Permohonan cuti telah diluluskan.' : 'The leave request has been approved.',
                    'REJECTED' => $isMalay ? 'Permohonan cuti telah ditolak.' : 'The leave request has been rejected.',
                    default => $isMalay ? 'Kelulusan direkodkan. Permohonan ini masih menunggu langkah kelulusan seterusnya.' : 'Your approval was recorded. This leave is awaiting the next approval step.',
                }
                    .(! empty($result['reason']) ? ($isMalay ? ' Sebab: ' : ' Reason: ').$result['reason'] : ''),
                'choices' => [['label' => $isMalay ? 'Lihat permohonan menunggu' : 'Show pending leave requests', 'prompt' => $isMalay ? 'Tunjukkan permohonan cuti yang menunggu semakan saya' : 'Show leave requests waiting for my review']],
            ],
            default => [
                'content' => $isMalay ? 'Langkah ini telah selesai. Mahu saya semak perkara lain yang memerlukan perhatian anda?' : 'That step is complete. Would you like me to check anything else that needs your attention?',
                'choices' => [['label' => $isMalay ? 'Semak kerja tertangguh' : 'Check pending work', 'prompt' => $isMalay ? 'Apa yang memerlukan perhatian saya?' : 'What needs my attention?']],
            ],
        };
    }

    /** @return array{content: string, choices: list<array<string, string>>} */
    private function quoteDeliveryNextStep(array $result, string $reference, bool $isMalay): array
    {
        $emailSent = ($result['email_status'] ?? null) === 'SENT';
        $hasWhatsapp = is_string($result['whatsapp_url'] ?? null) && $result['whatsapp_url'] !== '';
        $content = $emailSent
            ? ($isMalay ? 'Sebut harga telah dihantar melalui e-mel kepada '.($result['email_recipient'] ?? 'pelanggan').'.' : 'The quotation was sent by email to '.($result['email_recipient'] ?? 'the customer').'.')
            : ($isMalay ? 'Pautan sebut harga sedia.' : 'The quotation link is ready.');
        if ($hasWhatsapp) {
            $content .= $isMalay
                ? ' WhatsApp dibuka dengan mesej yang disediakan; tekan Hantar dan sahkan penghantaran dalam MyAtlas selepas itu.'
                : ' WhatsApp is ready with the message filled in; press Send, then confirm the hand-off in MyAtlas.';
        }

        $choices = [];
        if ($hasWhatsapp) {
            $choices[] = ['label' => $isMalay ? 'Buka WhatsApp' : 'Open WhatsApp', 'url' => $result['whatsapp_url']];
        }
        if (is_string($result['quote_url'] ?? null)) {
            $choices[] = ['label' => $isMalay ? 'Buka pautan sebut harga' : 'Open quotation link', 'url' => $result['quote_url']];
        }
        $choices[] = ['label' => $isMalay ? 'Semak tempahan' : 'Review booking', 'prompt' => ($isMalay ? 'Semak status tempahan ' : 'Check booking status ').$reference];

        return ['content' => $content, 'choices' => $choices];
    }
}
