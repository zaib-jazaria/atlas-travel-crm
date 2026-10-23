<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
        try {
            DB::transaction(function () use ($proposalId): void {
                $proposal = DB::table('atlas_ai_proposals')->where('id', $proposalId)->lockForUpdate()->first();
                if (! $proposal || $proposal->status === 'SUCCEEDED') {
                    return;
                }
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
                $action = $this->actions->get($proposal->action_name);
                $action->authorize($requester, $arguments);
                $executionActor = $proposal->action_name === 'leave.decide.v1' ? $approver : $requester;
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
                DB::table('atlas_ai_messages')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $proposal->conversation_id,
                    'role' => 'assistant', 'content' => $nextStep['content'],
                    'status' => $partial ? 'FAILED' : 'COMPLETED', 'response_metadata' => json_encode(['proposal_id' => $proposalId, 'action_name' => $proposal->action_name, 'execution_id' => DB::table('atlas_ai_executions')->where('proposal_id', $proposalId)->value('id'), 'result' => $result, 'follow_up' => $nextStep['choices']]),
                    'created_at' => now(), 'updated_at' => now()]);
            }, 3);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($proposalId, $exception): void {
                $proposal = DB::table('atlas_ai_proposals')->where('id', $proposalId)->lockForUpdate()->first();
                if (! $proposal || $proposal->status === 'SUCCEEDED') {
                    return;
                }
                $approval = DB::table('atlas_ai_approvals')->where('proposal_id', $proposalId)->where('decision', 'APPROVED')
                    ->where('revision', $proposal->revision)->where('content_hash', $proposal->content_hash)->orderByDesc('created_at')->first();
                if (! $approval) {
                    return;
                }
                DB::table('atlas_ai_proposals')->where('id', $proposalId)->update(['status' => 'FAILED', 'updated_at' => now()]);
                DB::table('atlas_ai_executions')->updateOrInsert(['proposal_id' => $proposalId], [
                    'id' => (string) Str::uuid(), 'account_book_id' => $proposal->account_book_id, 'executing_user_id' => $approval->approver_user_id,
                    'status' => 'FAILED', 'result' => json_encode(['message' => 'The action could not be completed safely.']),
                    'failure_code' => class_basename($exception), 'started_at' => now(), 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('atlas_ai_messages')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $proposal->conversation_id,
                    'role' => 'assistant', 'content' => 'The approved action could not be completed. No success was recorded; review the Atlas records before retrying.',
                    'status' => 'FAILED', 'response_metadata' => json_encode(['proposal_id' => $proposalId]), 'created_at' => now(), 'updated_at' => now()]);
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
            'booking.create_quote.v1' => [
                'content' => $isMalay ? 'Sebut harga telah disimpan. Mahu saya sediakan pautan WhatsApp untuk pelanggan, atau anda mahu semak tempahan dahulu?' : 'The quotation is saved. Would you like me to prepare its WhatsApp link for the customer, or review the booking first?',
                'choices' => array_values(array_filter([
                    ['label' => $isMalay ? 'Kongsi melalui WhatsApp' : 'Share on WhatsApp', 'prompt' => ($isMalay ? 'Hantar sebut harga tempahan ' : 'Share the quotation for booking ').$reference.' on WhatsApp'],
                    $bookingId !== '' ? ['label' => $isMalay ? 'Semak tempahan' : 'Review booking', 'url' => route('bookings.edit', ['id' => $bookingId], false)] : null,
                    ['label' => $isMalay ? 'Selesai buat masa ini' : 'Finish for now'],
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
            'booking.share_quote_whatsapp.v1' => [
                'content' => $isMalay ? 'Pautan sebut harga sedia. Buka WhatsApp di bawah dan tekan Hantar. Selepas itu, tandakan penghantaran di sini supaya status tempahan dikemas kini.' : 'The quotation link is ready. Open WhatsApp below and press Send. Then mark it as sent here so the booking status updates.',
                'choices' => [['label' => $isMalay ? 'Semak status tempahan' : 'Check booking status', 'prompt' => ($isMalay ? 'Semak status tempahan ' : 'Check booking status ').$reference]],
            ],
            'payment.record_receipt.v1' => [
                'content' => $isMalay ? 'Bayaran telah direkodkan. Mahu saya semak baki invois terkini atau tempahan lain yang memerlukan perhatian?' : 'The payment is recorded. Would you like me to check the updated invoice balance or other items needing attention?',
                'choices' => [
                    ['label' => $isMalay ? 'Semak invois tertunggak' : 'Check outstanding invoices', 'prompt' => $isMalay ? 'Tunjukkan invois tertunggak' : 'Show outstanding invoices'],
                    ['label' => $isMalay ? 'Semak kerja tertangguh' : 'Check pending work', 'prompt' => $isMalay ? 'Apa lagi yang memerlukan perhatian saya?' : 'What else needs my attention?'],
                ],
            ],
            'leave.apply.v1' => [
                'content' => $isMalay ? 'Permohonan cuti telah dihantar. Mahu saya semak baki cuti atau perkara lain yang menunggu tindakan anda?' : 'The leave request is submitted. Would you like me to check your leave balance or other work waiting for your attention?',
                'choices' => [
                    ['label' => $isMalay ? 'Semak baki cuti' : 'Check leave balance', 'prompt' => $isMalay ? 'Semak baki cuti saya' : 'Check my leave balance'],
                    ['label' => $isMalay ? 'Semak kerja tertangguh' : 'Check pending work', 'prompt' => $isMalay ? 'Apa lagi yang memerlukan perhatian saya?' : 'What else needs my attention?'],
                ],
            ],
            'leave.decide.v1' => [
                'content' => $isMalay ? 'Keputusan cuti telah direkodkan. Mahu saya tunjukkan permohonan lain yang menunggu semakan anda?' : 'The leave decision is recorded. Would you like me to show other requests waiting for your review?',
                'choices' => [['label' => $isMalay ? 'Lihat permohonan menunggu' : 'Show pending leave requests', 'prompt' => $isMalay ? 'Tunjukkan permohonan cuti yang menunggu semakan saya' : 'Show leave requests waiting for my review']],
            ],
            default => [
                'content' => $isMalay ? 'Langkah ini telah selesai. Mahu saya semak perkara lain yang memerlukan perhatian anda?' : 'That step is complete. Would you like me to check anything else that needs your attention?',
                'choices' => [['label' => $isMalay ? 'Semak kerja tertangguh' : 'Check pending work', 'prompt' => $isMalay ? 'Apa yang memerlukan perhatian saya?' : 'What needs my attention?']],
            ],
        };
    }
}
