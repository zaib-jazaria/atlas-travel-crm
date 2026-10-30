<?php

namespace App\Services\Assistant;

use App\Ai\Agents\MyAtlasAssistant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\Message;
use Throwable;

final class AssistantLaravelAiService
{
    public function __construct(
        private AssistantActorResolver $actors,
        private AssistantUsageBudget $usageBudget,
        private AssistantWorkflowCatalog $workflows,
    ) {}

    public function handle(string $messageId): void
    {
        $message = DB::table('atlas_ai_messages as message')
            ->join('atlas_ai_conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
            ->where('message.id', $messageId)
            ->first(['message.id', 'message.content', 'message.status', 'message.conversation_id', 'conversation.account_book_id', 'conversation.user_id']);
        if (! $message || $message->status === 'COMPLETED') {
            return;
        }

        DB::table('atlas_ai_messages')->where('id', $messageId)->update(['status' => 'PROCESSING', 'updated_at' => now()]);
        $usageId = null;
        $usageSettled = false;
        $taskId = null;
        try {
            if (! config('assistant.enabled') || ! filled(config('services.openai.api_key'))) {
                throw new \RuntimeException('MyAtlas AI is unavailable because the OpenAI provider is not configured.');
            }

            $actor = $this->actors->resolve($message->user_id, $message->account_book_id);
            $usageId = $this->usageBudget->reserve($actor, $message->conversation_id);
            [$taskId, $correlationId] = DB::transaction(function () use ($actor, $message, $messageId): array {
                $task = DB::table('atlas_ai_tasks')->where('source_message_id', $messageId)->lockForUpdate()->first();
                if ($task) {
                    DB::table('atlas_ai_tasks')->where('id', $task->id)->update([
                        'status' => 'IN_PROGRESS', 'pause_reason' => null, 'completed_at' => null, 'updated_at' => now(),
                    ]);

                    return [$task->id, $task->correlation_id];
                }

                $taskId = (string) Str::uuid();
                $correlationId = (string) Str::uuid();
                DB::table('atlas_ai_tasks')->insert([
                    'id' => $taskId, 'account_book_id' => $actor->companyId, 'requesting_user_id' => $actor->user->id,
                    'conversation_id' => $message->conversation_id, 'source_message_id' => $messageId,
                    'title' => mb_substr(trim(preg_replace('/\s+/u', ' ', $message->content) ?? $message->content), 0, 160),
                    'status' => 'IN_PROGRESS', 'resolved_records' => json_encode([]), 'supplied_fields' => json_encode([]),
                    'missing_fields' => json_encode([]), 'planned_steps' => json_encode([]), 'correlation_id' => $correlationId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                return [$taskId, $correlationId];
            }, 3);

            $history = DB::table('atlas_ai_messages')->where('conversation_id', $message->conversation_id)
                ->where('id', '!=', $messageId)->whereIn('role', ['user', 'assistant'])
                ->where('status', 'COMPLETED')->orderByDesc('created_at')->limit(12)->get(['role', 'content'])
                ->reverse()->map(fn (object $entry): Message => new Message($entry->role, $entry->content))->all();
            $pendingWork = DB::table('atlas_ai_proposals')->where('account_book_id', $actor->companyId)
                ->where('requesting_user_id', $actor->user->id)->where('conversation_id', $message->conversation_id)
                ->where('status', 'NEEDS_INPUT')->where('expires_at', '>', now())->orderByDesc('created_at')->limit(3)
                ->get(['id', 'action_name', 'arguments', 'missing_fields'])
                ->map(fn (object $proposal): string => $proposal->action_name.' proposal '.$proposal->id.' needs '.implode(', ', json_decode($proposal->missing_fields, true) ?: [])
                    .'; known arguments: '.json_encode(json_decode($proposal->arguments, true) ?: [], JSON_UNESCAPED_UNICODE))
                ->implode("\n");
            $agent = new MyAtlasAssistant(
                actor: $actor,
                messageId: $messageId,
                taskId: $taskId,
                workflowKnowledge: $this->workflows->instructionsFor($actor),
                conversationMessages: $history,
                pendingWork: $pendingWork,
            );
            $response = $agent->prompt(
                (string) $message->content,
                provider: Lab::OpenAI,
                model: (string) config('assistant.model'),
                timeout: (int) config('assistant.timeout_seconds'),
            );

            $this->usageBudget->settle($usageId, [
                'input_tokens' => $response->usage->inputTokens,
                'output_tokens' => $response->usage->outputTokens,
                'cached_input_tokens' => $response->usage->cacheReadInputTokens ?? 0,
                'provider' => $response->meta->provider ?? 'openai',
                'model' => $response->meta->model ?? config('assistant.model'),
            ]);
            $usageSettled = true;
            $metadata = $this->responseMetadata($response->toolResults->all());
            $metadata['task_id'] = $taskId;
            $metadata['correlation_id'] = $correlationId;
            $metadata['agent_engine'] = 'laravel_ai';
            $metadata['workflow_catalogue_version'] = (string) config('assistant_workflows.version');
            $this->complete($message, $this->readableReply($response->text, $metadata), $metadata);

            if (DB::table('atlas_ai_tasks')->where('id', $taskId)->value('status') === 'IN_PROGRESS') {
                DB::table('atlas_ai_tasks')->where('id', $taskId)->update([
                    'status' => 'COMPLETED', 'completed_at' => now(), 'next_step' => null,
                    'pause_reason' => null, 'updated_at' => now(),
                ]);
            }
        } catch (Throwable $exception) {
            if (is_string($usageId) && ! $usageSettled) {
                $this->usageBudget->release($usageId);
            }
            if (app()->environment('testing')) {
                throw $exception;
            }

            report($exception);
            $task = is_string($taskId) ? DB::table('atlas_ai_tasks')->where('id', $taskId)->first() : null;
            if ($task?->proposal_id) {
                $proposal = DB::table('atlas_ai_proposals')->where('id', $task->proposal_id)->first();
                if ($proposal && in_array($proposal->status, ['NEEDS_INPUT', 'READY_FOR_REVIEW', 'AWAITING_APPROVAL'], true)) {
                    $metadata = ['task_id' => $taskId, 'proposal_id' => $proposal->id, 'action_name' => $proposal->action_name,
                        'agent_engine' => 'laravel_ai', 'workflow_catalogue_version' => (string) config('assistant_workflows.version')];
                    $reply = $this->isMalay((string) $message->content)
                        ? 'Saya telah menyediakan cadangan. Sila semak kad tindakan dan lengkapkan maklumat atau kelulusan yang diperlukan.'
                        : 'I prepared a proposal. Please review the action card and provide any missing details or approval it requires.';
                    $this->complete($message, $reply, $metadata);

                    return;
                }
            }

            $reference = (string) Str::uuid();
            $reply = $this->isMalay((string) $message->content)
                ? "Saya tidak dapat menyelesaikan permintaan ini sekarang. Rujukan sokongan: {$reference}. Sila cuba lagi atau gunakan modul MyAtlas."
                : "I could not complete that request right now. Support reference: {$reference}. Please try again or use the MyAtlas module.";
            $this->fail($message, $reply, $reference);
        }
    }

    /** @param list<object> $toolResults @return array<string, mixed> */
    private function responseMetadata(array $toolResults): array
    {
        $data = [];
        $actionName = null;
        $proposalId = null;
        $nextStep = null;
        foreach ($toolResults as $toolResult) {
            $result = is_string($toolResult->result ?? null) ? json_decode($toolResult->result, true) : null;
            if (! is_array($result)) {
                continue;
            }
            if (is_string($result['action'] ?? null)) {
                $actionName = $result['action'];
            }
            if (is_string($result['proposal_id'] ?? null)) {
                $proposalId = $result['proposal_id'];
            }
            if (is_string($result['next_step'] ?? null)) {
                $nextStep = $result['next_step'];
            }
            if (is_array($result['data'] ?? null)) {
                $data[is_string($result['action'] ?? null) ? str_replace('.', '_', $result['action']) : 'records'] = $result['data'];
            }
        }

        $metadata = array_filter(['action_name' => $actionName, 'proposal_id' => $proposalId, 'next_step' => $nextStep],
            fn (mixed $value): bool => $value !== null);
        if ($data !== []) {
            $metadata['data'] = count($data) === 1 ? reset($data) : $data;
        }

        return $metadata;
    }

    /** @param array<string, mixed> $metadata */
    private function readableReply(string $reply, array $metadata): string
    {
        $reply = mb_substr(trim(strip_tags($reply)), 0, 1800);
        json_decode($reply, true);
        if ($reply !== '' && json_last_error() === JSON_ERROR_NONE) {
            $reply = '';
        }
        if ($reply !== '') {
            return $reply;
        }
        if (isset($metadata['proposal_id'])) {
            return 'I prepared a proposal. Please review the action card and approve it if the details are correct.';
        }

        return 'I checked the available MyAtlas records. Please review the results above and tell me which item you want to handle next.';
    }

    private function isMalay(string $text): bool
    {
        return preg_match('/\b(saya|mohon|tolong|boleh|cuti|pekerja|tunjuk|semak|carikan|berapa|siapa|apa|bagaimana|mana|untuk|dengan|pada|dari|dan|yang|ini|itu|tidak|belum|buat|bayaran|pelanggan|pembekal|laporan|gaji|permohonan|simpan|tuntutan|tarikh)\b/iu', $text) === 1;
    }

    /** @param array<string, mixed> $metadata */
    private function complete(object $message, string $reply, array $metadata): void
    {
        $now = now();
        DB::table('atlas_ai_messages')->insert([
            'id' => (string) Str::uuid(), 'conversation_id' => $message->conversation_id, 'role' => 'assistant',
            'content' => $reply, 'status' => 'COMPLETED', 'response_metadata' => json_encode($metadata),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('atlas_ai_messages')->where('id', $message->id)->update(['status' => 'COMPLETED', 'updated_at' => $now]);
        DB::table('atlas_ai_conversations')->where('id', $message->conversation_id)->update(['updated_at' => $now]);
    }

    private function fail(object $message, string $reply, string $reference): void
    {
        $now = now();
        DB::table('atlas_ai_messages')->where('id', $message->id)->update(['status' => 'FAILED', 'updated_at' => $now]);
        DB::table('atlas_ai_messages')->insert([
            'id' => (string) Str::uuid(), 'conversation_id' => $message->conversation_id, 'role' => 'assistant',
            'content' => $reply, 'status' => 'FAILED', 'response_metadata' => json_encode(['support_reference' => $reference]),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('atlas_ai_tasks')->where('source_message_id', $message->id)->update([
            'status' => 'FAILED', 'pause_reason' => 'The assistant run failed. Share its support reference with an administrator.',
            'updated_at' => $now,
        ]);
    }
}
