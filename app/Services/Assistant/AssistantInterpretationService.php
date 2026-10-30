<?php

namespace App\Services\Assistant;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AssistantInterpretationService
{
    public function __construct(
        private ModelClient $model,
        private AssistantActorResolver $actors,
        private AssistantContextBuilder $context,
        private AssistantActionRegistry $actions,
        private AssistantUsageBudget $usageBudget,
    ) {}

    public function handle(string $messageId): void
    {
        if (config('assistant.engine') === 'laravel_ai') {
            app(AssistantLaravelAiService::class)->handle($messageId);

            return;
        }

        $message = DB::table('atlas_ai_messages as message')->join('atlas_ai_conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
            ->where('message.id', $messageId)->first(['message.id', 'message.content', 'message.status', 'message.conversation_id',
                'conversation.account_book_id', 'conversation.user_id']);
        if (! $message || $message->status === 'COMPLETED') {
            return;
        }
        $language = $this->detectLanguage($message->content);
        DB::table('atlas_ai_messages')->where('id', $messageId)->update(['status' => 'PROCESSING', 'updated_at' => now()]);
        $usageId = null;
        $usageSettled = false;
        try {
            $actor = $this->actors->resolve($message->user_id, $message->account_book_id);
            if (! config('assistant.enabled') || config('assistant.provider') !== 'openai' || ! config('services.openai.api_key')) {
                throw new \RuntimeException('Atlas Assistant is currently unavailable.');
            }
            $usageId = $this->usageBudget->reserve($actor, $message->conversation_id);
            $context = $this->context->build($actor, $message->content);
            $pendingLeave = DB::table('atlas_ai_proposals')->where('account_book_id', $actor->companyId)->where('requesting_user_id', $actor->user->id)
                ->where('conversation_id', $message->conversation_id)->whereIn('action_name', ['leave.apply.v1', 'leave.decide.v1', 'claim.apply.v1', 'claim.decide.v1'])
                ->where('status', 'NEEDS_INPUT')->where('expires_at', '>', now())->orderByDesc('created_at')->first();
            if ($pendingLeave) {
                $context[str_starts_with($pendingLeave->action_name, 'claim.') ? 'pending_claim_action' : 'pending_leave_action'] = ['proposalId' => $pendingLeave->id, 'action' => $pendingLeave->action_name,
                    'arguments' => json_decode($pendingLeave->arguments, true), 'missing_fields' => json_decode($pendingLeave->missing_fields, true)];
            }
            $pendingProposal = DB::table('atlas_ai_proposals')->where('account_book_id', $actor->companyId)->where('requesting_user_id', $actor->user->id)
                ->where('conversation_id', $message->conversation_id)->where('status', 'NEEDS_INPUT')->where('expires_at', '>', now())
                ->orderByDesc('created_at')->first(['id', 'action_name', 'arguments', 'missing_fields']);
            if ($pendingProposal) {
                $context['pending_proposal'] = ['proposalId' => $pendingProposal->id, 'action' => $pendingProposal->action_name,
                    'arguments' => json_decode($pendingProposal->arguments, true), 'missing_fields' => json_decode($pendingProposal->missing_fields, true)];
            }
            $context['recent_conversation'] = DB::table('atlas_ai_messages')
                ->where('conversation_id', $message->conversation_id)
                ->where('id', '!=', $messageId)
                ->whereIn('role', ['user', 'assistant'])
                ->where('status', 'COMPLETED')
                ->orderByDesc('created_at')
                ->limit(8)
                ->get(['role', 'content'])
                ->reverse()
                ->map(fn (object $entry): array => ['role' => $entry->role, 'content' => $entry->content])
                ->values()
                ->all();
            $context['recent_successful_actions'] = DB::table('atlas_ai_executions as execution')
                ->join('atlas_ai_proposals as proposal', 'proposal.id', '=', 'execution.proposal_id')
                ->where('proposal.conversation_id', $message->conversation_id)
                ->where('execution.status', 'SUCCEEDED')
                ->whereIn('proposal.action_name', [
                    'booking.create_quote.v1', 'booking.confirm.v1', 'booking.share_quote_whatsapp.v1',
                    'payment.record_receipt.v1', 'payment.allocate_deposit.v1', 'leave.apply.v1', 'leave.decide.v1', 'claim.apply.v1', 'claim.decide.v1',
                    'travel.enquiry.save.v1', 'travel.traveller.save.v1',
                ])
                ->orderByDesc('execution.finished_at')->limit(5)->get(['proposal.action_name', 'execution.result'])
                ->map(function (object $entry): array {
                    $result = is_string($entry->result) ? json_decode($entry->result, true) : $entry->result;
                    if (! is_array($result)) {
                        return [];
                    }

                    return [
                        'action' => $entry->action_name,
                        'bookingReference' => $result['reference'] ?? $result['booking_reference'] ?? null,
                        'leaveRequestId' => $result['leave_request_id'] ?? null,
                        'claimId' => $result['claim_id'] ?? null,
                        'enquiryReference' => $result['reference'] ?? null,
                        'enquiryId' => $result['enquiryId'] ?? null,
                        'travellerId' => $result['travellerId'] ?? null,
                        'travelerName' => $result['travelerName'] ?? null,
                        'paymentRecorded' => ($result['status'] ?? null) === 'POSTED',
                        'status' => $result['status'] ?? null,
                    ];
                })->filter(fn (array $entry): bool => (is_string($entry['bookingReference'] ?? null) && $entry['bookingReference'] !== '')
                    || is_string($entry['claimId'] ?? null) || is_string($entry['leaveRequestId'] ?? null)
                    || is_string($entry['enquiryReference'] ?? null) || is_string($entry['travellerId'] ?? null) || ($entry['paymentRecorded'] ?? false))
                ->values()->all();
            $generated = $this->model->interpret($message->content, $context);
            $this->usageBudget->settle($usageId, $generated['usage']);
            $usageSettled = true;
            $response = $this->validateResponse($generated['response']);
            $actionName = $response['action_name'];
            if ($actionName === 'payroll.list.v1') {
                $employeeName = $this->payrollEmployeeName($message->content);
                if ($employeeName !== null) {
                    $response['arguments']['employeeName'] = $employeeName;
                    if (preg_match('/\b(?:20\d{2}|jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?|sep(?:tember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?|this month|last month)\b/iu', $message->content) !== 1) {
                        unset($response['arguments']['year'], $response['arguments']['month'], $response['arguments']['runId']);
                    }
                }
            }
            $continuedLeave = null;
            if (in_array($actionName, ['leave.apply.v1', 'leave.decide.v1', 'claim.apply.v1', 'claim.decide.v1'], true) && ! empty($response['arguments']['continueProposalId'])) {
                abort_unless($pendingLeave && $pendingLeave->id === $response['arguments']['continueProposalId'] && $pendingLeave->action_name === $actionName, 422);
                $previous = json_decode($pendingLeave->arguments, true);
                if (isset($response['arguments']['employeeName']) && ($previous['employeeName'] ?? null) !== $response['arguments']['employeeName']) {
                    unset($previous['employeeId']);
                }
                unset($response['arguments']['continueProposalId']);
                $response['arguments'] = [...$previous, ...$response['arguments']];
                $continuedLeave = $pendingLeave->id;
            }
            if ($actionName === 'report.sql.v1') {
                $report = app(SqlReportService::class)->answer($actor, $response['arguments'], $language, $message->id);
                $this->complete($message, $report['reply'], $report['metadata']);

                return;
            }
            try {
                $action = $this->actions->get($actionName);
            } catch (\InvalidArgumentException) {
                $action = $this->actions->get('assistant.unsupported.v1');
                $actionName = $action->name();
            }
            if ($actionName === 'assistant.unsupported.v1') {
                $isMyAtlasRequest = $this->isMyAtlasRequest($message->content);
                $reply = $isMyAtlasRequest
                    ? $response['reply']
                    : ($language === 'ms'
                        ? 'Saya boleh membantu dengan modul MyAtlas seperti Travel, Finance, Bank, HR, Atlas Marketing, Users dan Settings. Sila tanya soalan berkaitan MyAtlas.'
                        : 'I can help with MyAtlas modules such as Travel, Finance, Bank, HR, Atlas Marketing, Users and Settings. Please ask a question related to MyAtlas.');
                $metadata = [
                    'intent' => 'unsupported',
                    'action_name' => $actionName,
                ];
                $followUps = $this->workflowFollowUps($message->content, $context, $language);
                if ($followUps !== []) {
                    $metadata['follow_up'] = $followUps;
                }
                $this->complete($message, $reply, $metadata);

                return;
            }
            if ($response['schema_version'] !== $action->schemaVersion()) {
                throw new \UnexpectedValueException('The model returned an unsupported action schema version.');
            }
            $action->authorize($actor, $response['arguments']);
            if (! $action->mutates()) {
                if ($actionName === 'assistant.help.v1') {
                    $metadata = ['intent' => $response['intent'], 'action_name' => $actionName];
                    $followUps = $this->workflowFollowUps($message->content, $context, $language);
                    if ($followUps !== []) {
                        $metadata['follow_up'] = $followUps;
                    }
                    $this->complete($message, $response['reply'], $metadata);

                    return;
                }
                $data = $action->read($actor, $response['arguments']);
                $reply = $this->hasEmptyReadResults($data)
                    ? ($language === 'ms'
                        ? 'Tiada rekod sepadan dalam modul yang boleh saya akses sekarang. Mahu saya semak status atau modul lain?'
                        : 'I could not find matching records in the modules I can access right now. Would you like me to check another status or module?')
                    : $response['reply'];
                if ($actionName === 'payroll.list.v1' && filled($response['arguments']['employeeName'] ?? null) && ! $this->hasEmptyReadResults($data)) {
                    $reply = $language === 'ms'
                        ? 'Berikut ialah rekod gaji yang sepadan dengan '.$response['arguments']['employeeName'].'.'
                        : 'Here are the payroll records matching '.$response['arguments']['employeeName'].'.';
                }
                $metadata = ['data' => $data, 'intent' => $response['intent'], 'action_name' => $actionName];
                $followUps = $this->readFollowUps($actionName, $data, $language);
                if ($followUps !== []) {
                    $metadata['follow_up'] = $followUps;
                }
                $this->complete($message, $reply, $metadata);

                return;
            }

            $arguments = $action->validate($actor, $response['arguments'], $messageId);
            $missing = array_values(array_slice($arguments['_missing_fields'] ?? [], 0, 15));
            $candidates = array_values(array_slice($arguments['_candidate_selections'] ?? [], 0, 10));
            $preview = $action->preview($actor, $arguments);
            $warnings = array_values(array_slice(array_filter($response['warnings'], 'is_string'), 0, 5));
            $warnings = array_values(array_unique([...$warnings, ...($arguments['_warnings'] ?? [])]));
            $executableArguments = array_diff_key($arguments, array_flip(['_missing_fields', '_candidate_selections', '_warnings']));
            $fingerprint = $missing === [] ? $action->fingerprint($actor, $executableArguments) : [];
            if ($candidates !== []) {
                $preview['candidate_selections'] = $candidates;
            }
            $hash = CanonicalProposal::hash(['action_name' => $actionName, 'schema_version' => $action->schemaVersion(),
                'arguments' => $executableArguments, 'target_fingerprint' => $fingerprint]);
            $proposalId = (string) Str::uuid();
            $now = now();
            DB::table('atlas_ai_proposals')->insert([
                'id' => $proposalId, 'account_book_id' => $actor->companyId, 'requesting_user_id' => $actor->user->id,
                'conversation_id' => $message->conversation_id, 'message_id' => $messageId,
                'action_name' => $actionName, 'schema_version' => $action->schemaVersion(), 'arguments' => json_encode($executableArguments),
                'preview' => json_encode($preview), 'missing_fields' => json_encode($missing), 'warnings' => json_encode($warnings),
                'side_effects' => json_encode($preview['side_effects'] ?? []), 'target_fingerprint' => json_encode($fingerprint),
                'required_permission' => $this->requiredPermission($actionName), 'risk_level' => $this->riskLevel($actionName),
                'status' => $missing === [] ? 'READY_FOR_REVIEW' : 'NEEDS_INPUT', 'revision' => 1, 'content_hash' => $hash,
                'idempotency_key' => hash('sha256', $proposalId.'|'.$actor->companyId),
                'expires_at' => Carbon::now()->addMinutes((int) config('assistant.proposal_expiry_minutes')),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($continuedLeave) {
                DB::table('atlas_ai_proposals')->where('id', $continuedLeave)->where('status', 'NEEDS_INPUT')->update(['status' => 'REJECTED', 'updated_at' => now()]);
            }
            $reply = $missing === [] ? $response['reply'] : $this->missingFieldsReply($missing, $language);
            if ($missing === [] && in_array($actionName, ['leave.apply.v1', 'leave.decide.v1', 'claim.apply.v1', 'claim.decide.v1', 'payroll.period.open.v1', 'payroll.line.save.v1'], true)) {
                $reply = $language === 'ms' ? 'Sila semak butiran di bawah dan sahkan tindakan ini. Tiada perubahan dibuat sebelum pengesahan.'
                    : 'Please review the details below and confirm this action. No change is made before confirmation.';
            }
            $this->complete($message, $reply, ['intent' => $response['intent'], 'action_name' => $actionName, 'proposal_id' => $proposalId]);
        } catch (AssistantBudgetExceededException $exception) {
            $reply = $language === 'ms'
                ? 'Had penggunaan AI bulanan syarikat telah dicapai. Sila cuba lagi pada bulan hadapan atau hubungi pentadbir.'
                : $exception->getMessage();
            $this->fail($message, $reply);
        } catch (ValidationException $exception) {
            $detail = collect($exception->errors())->flatten()->first();
            $reply = $language === 'ms'
                ? 'Sila semak maklumat permintaan dan cuba lagi.'
                : (is_string($detail) ? $detail : 'Please check the request details and try again.');
            $this->fail($message, $reply);
        } catch (Throwable $exception) {
            if (is_string($usageId) && ! $usageSettled) {
                $this->usageBudget->release($usageId);
            }
            report($exception);
            if (app()->environment('testing')) {
                throw $exception;
            }
            $reply = $language === 'ms'
                ? 'Permintaan itu tidak dapat disediakan dengan selamat. Sila cuba lagi atau gunakan borang MyAtlas.'
                : 'I could not safely prepare that request. Please try again or use the MyAtlas form.';
            $this->fail($message, $reply);
        }
    }

    private function fail(object $message, string $reply): void
    {
        $now = now();
        DB::table('atlas_ai_messages')->where('id', $message->id)->update(['status' => 'FAILED', 'updated_at' => $now]);
        DB::table('atlas_ai_messages')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $message->conversation_id,
            'role' => 'assistant', 'content' => mb_substr($reply, 0, 1000), 'status' => 'FAILED',
            'created_at' => $now, 'updated_at' => $now]);
    }

    /** @return array<string, mixed> */
    private function validateResponse(array $response): array
    {
        $required = ['reply', 'intent', 'action_name', 'schema_version', 'arguments', 'missing_fields', 'candidate_selections', 'warnings', 'requires_confirmation'];
        if (array_diff($required, array_keys($response)) !== [] || ! is_string($response['reply']) || ! is_string($response['intent'])
            || ! is_string($response['action_name']) || ! is_int($response['schema_version']) || ! is_array($response['arguments'])
            || ! is_array($response['warnings']) || ! is_array($response['missing_fields']) || ! is_array($response['candidate_selections'])) {
            throw new \UnexpectedValueException('Model output did not satisfy the assistant response schema.');
        }
        $response['reply'] = mb_substr(strip_tags($response['reply']), 0, 1500);
        $response['intent'] = mb_substr($response['intent'], 0, 80);
        $response['warnings'] = array_slice($response['warnings'], 0, 5);

        return $response;
    }

    private function complete(object $message, string $reply, array $metadata): void
    {
        $now = now();
        DB::table('atlas_ai_messages')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $message->conversation_id,
            'role' => 'assistant', 'content' => $reply, 'status' => 'COMPLETED', 'response_metadata' => json_encode($metadata),
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('atlas_ai_messages')->where('id', $message->id)->update(['status' => 'COMPLETED', 'updated_at' => $now]);
        DB::table('atlas_ai_conversations')->where('id', $message->conversation_id)->update(['updated_at' => $now]);
    }

    private function missingFieldsReply(array $missing, string $language): string
    {
        $labels = $language === 'ms' ? [
            'customerName' => 'nama pelanggan', 'customerEmail' => 'e-mel pelanggan', 'customerPhone' => 'nombor telefon pelanggan',
            'packageName' => 'nama pakej', 'departureDate' => 'tarikh berlepas', 'travelers' => 'bilangan pengembara',
            'sellUnitPrice' => 'harga jualan seunit', 'bookingReference' => 'nombor rujukan tempahan', 'amount' => 'jumlah',
            'date' => 'tarikh', 'method' => 'kaedah bayaran', 'reference' => 'nombor rujukan', 'notes' => 'catatan',
            'employeeName' => 'nama pekerja', 'leaveType' => 'jenis cuti', 'startDate' => 'tarikh mula',
            'endDate' => 'tarikh tamat', 'reason' => 'sebab', 'decision' => 'keputusan', 'requestId' => 'nombor permohonan',
            'attachmentId' => 'lampiran resit',
        ] : [
            'customerName' => 'customer name', 'customerEmail' => 'customer email address', 'customerPhone' => 'customer phone number',
            'packageName' => 'travel package', 'departureDate' => 'departure date', 'travelers' => 'number of travellers',
            'sellUnitPrice' => 'selling price per traveller', 'bookingReference' => 'booking reference', 'amount' => 'amount',
            'date' => 'date', 'method' => 'payment method', 'reference' => 'reference', 'notes' => 'notes',
            'claimDate' => 'claim date', 'category' => 'claim category', 'description' => 'description', 'distanceKm' => 'distance in kilometres', 'employeeName' => 'employee name', 'leaveType' => 'leave type', 'startDate' => 'leave start date',
            'year' => 'payroll year', 'month' => 'payroll month', 'runId' => 'payroll period',
            'grossWages' => 'gross wages', 'epfEmployee' => 'employee EPF', 'epfEmployer' => 'employer EPF',
            'socsoEmployee' => 'employee SOCSO', 'socsoEmployer' => 'employer SOCSO',
            'eisEmployee' => 'employee EIS', 'eisEmployer' => 'employer EIS', 'pcb' => 'PCB', 'cp38' => 'CP38', 'skbbkEmployee' => 'employee SKBBK',
            'endDate' => 'leave end date', 'reason' => 'reason', 'decision' => 'decision', 'requestId' => 'request to review',
            'attachmentId' => 'receipt attachment',
        ];
        $missingLabels = array_map(fn (string $field): string => $labels[$field] ?? $this->humanizeField($field), $missing);

        if ($language === 'ms') {
            return 'Untuk meneruskan, saya perlukan maklumat berikut: '.implode(', ', $missingLabels).'.';
        }

        return 'To continue, I still need: '.implode(', ', $missingLabels).'.';
    }

    private function humanizeField(string $field): string
    {
        return mb_strtolower(str_replace('_', ' ', preg_replace('/(?<!^)[A-Z]/', ' $0', $field) ?? $field));
    }

    /** @param array<string, mixed> $data */
    private function hasEmptyReadResults(array $data): bool
    {
        $collections = array_filter($data, fn (mixed $value): bool => is_array($value) && array_is_list($value));

        return $collections !== [] && collect($collections)->every(fn (array $rows): bool => $rows === []);
    }

    private function detectLanguage(string $message): string
    {
        $tokens = preg_split('/[^\pL\pN]+/u', mb_strtolower($message), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $malayMarkers = ['saya', 'nak', 'mohon', 'tolong', 'boleh', 'cuti', 'pekerja', 'tunjuk', 'semak', 'carikan', 'berapa', 'siapa', 'apa', 'bagaimana', 'mana', 'untuk', 'dengan', 'pada', 'dari', 'dan', 'yang', 'ini', 'itu', 'ada', 'tak', 'tidak', 'belum', 'akan', 'buat', 'bayaran', 'akaun', 'pembekal', 'pelanggan', 'laporan', 'gaji', 'permohonan', 'simpan', 'tuntutan', 'berikan', 'tarikh'];
        $englishMarkers = ['the', 'a', 'an', 'for', 'with', 'please', 'show', 'find', 'get', 'how', 'what', 'where', 'when', 'can', 'my', 'me', 'is', 'are', 'leave', 'employee', 'invoice', 'booking', 'payment'];
        $malayCount = count(array_intersect($tokens, $malayMarkers));
        $englishCount = count(array_intersect($tokens, $englishMarkers));

        return $malayCount > 0 && $malayCount >= $englishCount ? 'ms' : 'en';
    }

    /** @return list<array{label: string, prompt?: string}> */
    private function readFollowUps(string $action, array $data, string $language): array
    {
        if ($action === 'module.records.v1') {
            foreach ($data as $resource => $rows) {
                if (is_array($rows) && isset($rows[0]['open']) && is_string($rows[0]['open'])) {
                    return [[
                        'label' => ($language === 'ms' ? 'Buka ' : 'Open ').str_replace('-', ' ', (string) $resource),
                        'url' => $rows[0]['open'],
                    ]];
                }
            }
        }

        if ($action === 'booking.details.v1' && is_array($data['booking'] ?? null)) {
            $booking = $data['booking'];
            $reference = (string) ($booking['reference'] ?? '');
            if (($booking['status'] ?? '') === 'QUOTED' && $reference !== '') {
                return [['label' => $language === 'ms' ? 'Sahkan tempahan ini' : 'Confirm this booking', 'prompt' => ($language === 'ms' ? 'Sahkan tempahan ' : 'Confirm booking ').$reference]];
            }
            if (($booking['status'] ?? '') === 'CONFIRMED' && $reference !== '') {
                return [['label' => $language === 'ms' ? 'Rekod bayaran diterima' : 'Record payment received', 'prompt' => ($language === 'ms' ? 'Rekod bayaran diterima untuk tempahan ' : 'Record payment received for booking ').$reference]];
            }
        }

        if ($action === 'payment.outstanding.v1' && ! empty($data['payments'])) {
            $choices = [];
            foreach (array_slice($data['payments'], 0, 3) as $payment) {
                if (! is_array($payment) || ! is_string($payment['reference'] ?? null)) {
                    continue;
                }
                $reference = $payment['reference'];
                $choices[] = [
                    'label' => ($language === 'ms' ? 'Rekod bayaran · ' : 'Record payment · ').$reference,
                    'prompt' => ($language === 'ms' ? 'Rekod bayaran diterima untuk tempahan ' : 'Record payment received for booking ').$reference,
                ];
            }
            $choices[] = ['label' => $language === 'ms' ? 'Semak kerja tertangguh' : 'Check pending work', 'prompt' => $language === 'ms' ? 'Apa lagi yang memerlukan perhatian saya?' : 'What else needs my attention?'];

            return $choices;
        }

        if ($action === 'leave.balance.v1') {
            return [['label' => $language === 'ms' ? 'Mohon cuti' : 'Apply for leave', 'prompt' => $language === 'ms' ? 'Saya mahu memohon cuti' : 'I want to apply for leave']];
        }

        if ($action === 'leave.pending.v1') {
            return [['label' => $language === 'ms' ? 'Semak permohonan seterusnya' : 'Review the next request', 'prompt' => $language === 'ms' ? 'Tunjukkan permohonan cuti yang menunggu semakan saya' : 'Show leave requests waiting for my review']];
        }

        if ($action !== 'work.attention.v1') {
            return [];
        }

        $followUps = [];
        $options = [
            'travel_reminders' => [
                'en' => ['Review Travel reminders', 'Show Travel reminders and what is due next'],
                'ms' => ['Semak peringatan Travel', 'Tunjukkan peringatan Travel dan tindakan seterusnya'],
            ],
            'leave_requests' => [
                'en' => ['Review leave requests', 'Show leave requests waiting for my review'],
                'ms' => ['Semak permohonan cuti', 'Tunjukkan permohonan cuti yang menunggu semakan saya'],
            ],
            'claims' => [
                'en' => ['Review pending claims', 'Show claims waiting for review'],
                'ms' => ['Semak tuntutan tertangguh', 'Tunjukkan tuntutan yang menunggu semakan'],
            ],
            'unpaid_invoices' => [
                'en' => ['Review unpaid invoices', 'Show outstanding invoices'],
                'ms' => ['Semak invois belum dibayar', 'Tunjukkan invois tertunggak'],
            ],
            'supplier_bills' => [
                'en' => ['Review supplier bills', 'Show outstanding supplier bills'],
                'ms' => ['Semak bil pembekal', 'Tunjukkan bil pembekal tertunggak'],
            ],
            'payroll' => [
                'en' => ['Review draft payroll', 'Show draft payroll periods'],
                'ms' => ['Semak draf gaji', 'Tunjukkan tempoh gaji berstatus draf'],
            ],
            'bank_reconciliation' => [
                'en' => ['Review bank reconciliations', 'Show draft bank reconciliations'],
                'ms' => ['Semak penyata bank', 'Tunjukkan penyesuaian bank berstatus draf'],
            ],
            'commissions' => [
                'en' => ['Review pending commissions', 'Show commissions awaiting review'],
                'ms' => ['Semak komisen tertangguh', 'Tunjukkan komisen yang menunggu semakan'],
            ],
            'attendance' => [
                'en' => ['Review open attendance records', 'Show employees still clocked in'],
                'ms' => ['Semak rekod kehadiran terbuka', 'Tunjukkan pekerja yang masih belum daftar keluar'],
            ],
        ];

        foreach ($options as $key => $translations) {
            if (! empty($data[$key])) {
                [$label, $prompt] = $translations[$language] ?? $translations['en'];
                $followUps[] = ['label' => $label, 'prompt' => $prompt];
            }
        }

        $followUps[] = ['label' => $language === 'ms' ? 'Selesai buat masa ini' : 'Finish for now'];

        return $followUps;
    }

    /** @return list<array{label: string, url: string}> */
    private function workflowFollowUps(string $message, array $context, string $language): array
    {
        $text = mb_strtolower($message);
        $keywords = [
            'Dashboard' => '/\b(dashboard|ringkasan)\b/iu',
            'Travel' => '/\b(travel|booking|quotation|quote|enquiry|departure|passenger|tour\s*load|commission|tempahan|sebut\s*harga|pertanyaan|berlepas|penumpang|komisen)\b/iu',
            'Finance' => '/\b(finance|invoice|supplier|journal|inventory|myinvois|accounts?|invois|pembekal|jurnal|stok|kewangan)\b/iu',
            'Bank' => '/\b(bank|cash|reconciliation|transfer|banking|tunai|penyesuaian|pindahan|resit)\b/iu',
            'HR' => '/\b(hr|leave|claim|employee|payroll|attendance|overtime|statutory|cuti|tuntutan|pekerja|gaji|kehadiran|lebih\s*masa|berkanun)\b/iu',
            'Atlas Marketing' => '/\b(marketing|campaign|material|pemasaran|kempen|bahan)\b/iu',
            'Users' => '/\b(user|users|role|permission|access|pengguna|peranan|kebenaran|akses)\b/iu',
            'Settings' => '/\b(setting|settings|company|branch|profile|tetapan|syarikat|cawangan|profil)\b/iu',
        ];
        $choices = [];
        foreach ($keywords as $module => $pattern) {
            if (preg_match($pattern, $text) !== 1) {
                continue;
            }
            foreach ($context['workflow_guides'] ?? [] as $guide) {
                if (($guide['module'] ?? null) !== $module || ! is_string($guide['url'] ?? null)) {
                    continue;
                }
                $choices[] = ['label' => ($language === 'ms' ? 'Buka aliran kerja ' : 'Open ').$module, 'url' => $guide['url']];
                break;
            }
        }

        return array_slice($choices, 0, 2);
    }

    private function isMyAtlasRequest(string $message): bool
    {
        return preg_match('/\b(myatlas|atlas|dashboard|overview|ringkasan|travel|booking|quotation|quote|enquiry|departure|passenger|tour\s*load|commission|finance|invoice|supplier|journal|inventory|myinvois|bank|cash|reconciliation|transfer|hr|leave|claim|employee|payroll|attendance|overtime|statutory|marketing|campaign|material|user|role|permission|access|setting|company|branch|tempahan|sebut\s*harga|pertanyaan|berlepas|penumpang|komisen|invois|pembekal|jurnal|stok|kewangan|tunai|penyesuaian|pindahan|cuti|tuntutan|pekerja|gaji|kehadiran|lebih\s*masa|berkanun|pemasaran|kempen|bahan|pengguna|peranan|kebenaran|akses|tetapan|syarikat|cawangan)\b/iu', $message) === 1;
    }

    private function payrollEmployeeName(string $message): ?string
    {
        if (preg_match('/\b(?:payroll|salary)\s+(?:records?\s+)?for\s+(.+?)(?:\s+(?:in|during|on|from|between)\b|[?.!,]|$)/iu', $message, $matches) !== 1) {
            return null;
        }
        $name = trim($matches[1]);
        if ($name === '' || mb_strlen($name) > 200 || preg_match('/^(?:all|the|this|last|next|current|previous|\d{4})\b|^(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)/iu', $name) === 1) {
            return null;
        }

        return $name;
    }

    private function requiredPermission(string $action): string
    {
        return match ($action) {
            'payment.record_receipt.v1' => 'travel.payment.record', 'payment.allocate_deposit.v1' => 'travel.deposit.allocate', 'leave.apply.v1' => 'hr.leave.apply',
            'claim.apply.v1', 'claim.decide.v1' => 'hr.claims.manage', 'payroll.period.open.v1', 'payroll.line.save.v1' => 'hr.payroll.manage',
            'leave.decide.v1' => 'hr.leave.decide', 'booking.confirm.v1' => 'travel.booking.confirm',
            default => 'travel.booking.create_quote',
        };
    }

    private function riskLevel(string $action): string
    {
        return in_array($action, ['payment.record_receipt.v1', 'payment.allocate_deposit.v1'], true) || str_starts_with($action, 'payroll.') ? 'FINANCIAL' : ((str_starts_with($action, 'leave.') || str_starts_with($action, 'claim.')) ? 'HR' : 'STANDARD');
    }
}
