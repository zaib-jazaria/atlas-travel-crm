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
                $partial = ! empty($result['invoice_error']);
                $status = $partial ? 'PARTIAL' : 'SUCCEEDED';
                DB::table('atlas_ai_executions')->insert([
                    'id' => (string) Str::uuid(), 'proposal_id' => $proposalId, 'account_book_id' => $proposal->account_book_id,
                    'executing_user_id' => $executionActor->user->id, 'status' => $status, 'result' => json_encode($result),
                    'affected_record_ids' => json_encode($this->affectedIds($result)), 'failure_code' => $partial ? 'finance_sync_attention' : null,
                    'started_at' => $now, 'finished_at' => now(), 'created_at' => $now, 'updated_at' => now(),
                ]);
                DB::table('atlas_ai_proposals')->where('id', $proposalId)->update(['status' => $partial ? 'FAILED' : 'SUCCEEDED', 'updated_at' => now()]);
                $content = $partial
                    ? 'The booking was confirmed, but its Finance invoice needs attention.'
                    : ($proposal->action_name === 'booking.share_quote_whatsapp.v1'
                        ? 'The quotation link is ready. Open WhatsApp below and press Send to deliver it to the customer.'
                        : 'Approved action completed.');
                DB::table('atlas_ai_messages')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $proposal->conversation_id,
                    'role' => 'assistant', 'content' => $content,
                    'status' => $partial ? 'FAILED' : 'COMPLETED', 'response_metadata' => json_encode(['proposal_id' => $proposalId, 'action_name' => $proposal->action_name, 'execution_id' => DB::table('atlas_ai_executions')->where('proposal_id', $proposalId)->value('id'), 'result' => $result]),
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
}
