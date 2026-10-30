<?php

namespace App\Services\Assistant;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AssistantToolActionRunner
{
    public function __construct(private AssistantActionRegistry $actions) {}

    /** @return array<string, mixed> */
    public function run(AssistantActor $actor, string $messageId, string $taskId, string $actionName, array $arguments): array
    {
        $action = $this->actions->get($actionName);
        $action->authorize($actor, $arguments);

        if (! $action->mutates()) {
            $result = $action->read($actor, $arguments);
            $module = $this->moduleFor($actionName, $arguments);
            $workflow = $actionName === 'module.records.v1'
                ? $module.'.'.$arguments['resource']
                : $actionName;
            $this->updateTask($taskId, [
                'status' => 'IN_PROGRESS',
                'module' => $module,
                'workflow_key' => $workflow,
                'resolved_records' => $this->recordIds($result),
                'result' => $result,
            ]);

            return ['outcome' => 'read_complete', 'action' => $actionName, 'data' => $result];
        }

        $conversationId = (string) DB::table('atlas_ai_messages')->where('id', $messageId)->value('conversation_id');
        $task = DB::table('atlas_ai_tasks')->where('id', $taskId)->where('account_book_id', $actor->companyId)
            ->where('requesting_user_id', $actor->user->id)->first();
        abort_unless($task && $task->source_message_id === $messageId && $task->conversation_id === $conversationId, 404);

        if ($task->proposal_id !== null) {
            return ['outcome' => 'blocked', 'message' => 'This request already has a prepared proposal. Continue that proposal before preparing another change.'];
        }

        $continuedProposalId = $arguments['continueProposalId'] ?? null;
        unset($arguments['continueProposalId']);
        $continuedProposal = null;
        if (is_string($continuedProposalId)) {
            $continuedProposal = DB::table('atlas_ai_proposals')->where('id', $continuedProposalId)
                ->where('account_book_id', $actor->companyId)->where('requesting_user_id', $actor->user->id)
                ->where('conversation_id', $conversationId)->where('action_name', $actionName)
                ->where('status', 'NEEDS_INPUT')->where('expires_at', '>', now())->first();
            abort_unless($continuedProposal, 404);
            $previousArguments = json_decode($continuedProposal->arguments, true, 32, JSON_THROW_ON_ERROR);
            if (isset($arguments['employeeName']) && ($previousArguments['employeeName'] ?? null) !== $arguments['employeeName']) {
                unset($previousArguments['employeeId']);
            }
            $arguments = [...$previousArguments, ...$arguments];
        }

        $fingerprintOfProposal = CanonicalProposal::hash(['action_name' => $actionName, 'arguments' => $arguments]);
        $idempotencyKey = hash('sha256', "{$taskId}|{$fingerprintOfProposal}");
        $existing = $continuedProposal ?? DB::table('atlas_ai_proposals')->where('account_book_id', $actor->companyId)
            ->where('idempotency_key', $idempotencyKey)->first();
        if ($existing && ! $continuedProposal) {
            $this->updateTask($taskId, ['proposal_id' => $existing->id, 'workflow_key' => $actionName, 'status' => $existing->status]);

            return $this->proposalResult($existing);
        }

        $validated = $action->validate($actor, $arguments, $messageId);
        $missing = array_values(array_slice($validated['_missing_fields'] ?? [], 0, 15));
        $candidates = array_values(array_slice($validated['_candidate_selections'] ?? [], 0, 10));
        $warnings = array_values(array_unique(array_slice(array_filter([
            ...($validated['_warnings'] ?? []),
        ], 'is_string'), 0, 5)));
        $executableArguments = array_diff_key($validated, array_flip(['_missing_fields', '_candidate_selections', '_warnings']));
        $preview = $action->preview($actor, $validated);
        if ($candidates !== []) {
            $preview['candidate_selections'] = $candidates;
        }
        $fingerprint = $missing === [] ? $action->fingerprint($actor, $executableArguments) : [];
        $hash = CanonicalProposal::hash(['action_name' => $actionName, 'schema_version' => $action->schemaVersion(),
            'arguments' => $executableArguments, 'target_fingerprint' => $fingerprint]);
        $proposalId = (string) Str::uuid();
        $timestamp = now();

        $proposalValues = [
            'id' => $proposalId, 'account_book_id' => $actor->companyId, 'requesting_user_id' => $actor->user->id,
            'conversation_id' => $conversationId, 'message_id' => $messageId, 'action_name' => $actionName,
            'task_id' => $taskId, 'schema_version' => $action->schemaVersion(), 'arguments' => json_encode($executableArguments),
            'preview' => json_encode($preview), 'missing_fields' => json_encode($missing), 'warnings' => json_encode($warnings),
            'side_effects' => json_encode($preview['side_effects'] ?? []), 'target_fingerprint' => json_encode($fingerprint),
            'required_permission' => $this->permissionFor($actionName, $arguments), 'risk_level' => $this->riskFor($actionName, $arguments),
            'status' => $missing === [] ? 'READY_FOR_REVIEW' : 'NEEDS_INPUT', 'revision' => $continuedProposal ? $continuedProposal->revision + 1 : 1,
            'content_hash' => $hash, 'idempotency_key' => $idempotencyKey,
            'expires_at' => Carbon::now()->addMinutes((int) config('assistant.proposal_expiry_minutes')),
            'updated_at' => $timestamp,
        ];
        if ($continuedProposal) {
            unset($proposalValues['id']);
            DB::table('atlas_ai_proposals')->where('id', $continuedProposal->id)->update($proposalValues);
            DB::table('atlas_ai_tasks')->where('id', $continuedProposal->task_id)->update([
                'status' => 'SUPERSEDED', 'pause_reason' => 'Resumed by a follow-up message in this conversation.',
                'completed_at' => $timestamp, 'updated_at' => $timestamp,
            ]);
            $proposalId = $continuedProposal->id;
        } else {
            $proposalValues['created_at'] = $timestamp;
            DB::table('atlas_ai_proposals')->insert($proposalValues);
        }
        $status = $missing === [] ? 'AWAITING_APPROVAL' : 'NEEDS_INPUT';
        $this->updateTask($taskId, [
            'module' => $this->moduleFor($actionName, $arguments), 'workflow_key' => $actionName, 'status' => $status,
            'supplied_fields' => $executableArguments, 'missing_fields' => $missing,
            'planned_steps' => [['action' => $actionName, 'status' => $status]], 'proposal_id' => $proposalId,
            'next_step' => $missing === [] ? 'Review the prepared proposal and approve it if correct.' : 'Provide the missing information to complete the proposal.',
            'pause_reason' => $missing === [] ? 'Approval is required before the existing MyAtlas service can make this change.' : 'Information is needed before the proposal is ready for review.',
        ]);

        return [
            'outcome' => $missing === [] ? 'awaiting_approval' : 'needs_input', 'proposal_id' => $proposalId,
            'action' => $actionName, 'preview' => $preview, 'missing_fields' => $missing, 'warnings' => $warnings,
            'next_step' => $missing === [] ? 'The user must review this exact proposal in MyAtlas before execution.' : 'Ask for the listed missing details.',
        ];
    }

    /** @return array<string, mixed> */
    private function proposalResult(object $proposal): array
    {
        return [
            'outcome' => in_array($proposal->status, ['READY_FOR_REVIEW', 'AWAITING_APPROVAL'], true) ? 'awaiting_approval' : mb_strtolower($proposal->status),
            'proposal_id' => $proposal->id,
            'action' => $proposal->action_name,
            'preview' => json_decode($proposal->preview, true),
            'missing_fields' => json_decode($proposal->missing_fields, true) ?: [],
        ];
    }

    /** @param array<string, mixed> $changes */
    private function updateTask(string $taskId, array $changes): void
    {
        DB::table('atlas_ai_tasks')->where('id', $taskId)->update([...$changes, 'updated_at' => now()]);
    }

    /** @param array<string, mixed> $result @return list<string> */
    private function recordIds(array $result): array
    {
        $ids = [];
        $visit = function (array $values) use (&$visit, &$ids): void {
            foreach ($values as $key => $value) {
                if (is_array($value)) {
                    $visit($value);
                } elseif (is_string($value) && is_string($key) && preg_match('/(?:^id$|_id$|Id$)/', $key) === 1) {
                    $ids[] = $value;
                }
            }
        };
        $visit($result);

        return array_slice(array_values(array_unique($ids)), 0, 50);
    }

    private function moduleFor(string $actionName, array $arguments = []): string
    {
        if ($actionName === 'module.records.v1') {
            return in_array($arguments['module'] ?? '', ['travel', 'hr'], true) ? $arguments['module'] : 'travel_hr';
        }

        return match (true) {
            str_starts_with($actionName, 'booking.'), str_starts_with($actionName, 'payment.'), str_starts_with($actionName, 'package.'), str_starts_with($actionName, 'travel.') => 'travel',
            str_starts_with($actionName, 'leave.'), str_starts_with($actionName, 'claim.'), str_starts_with($actionName, 'payroll.') => 'hr',
            default => 'travel_hr',
        };
    }

    private function permissionFor(string $actionName, array $arguments = []): string
    {
        if ($actionName === 'travel.workflow.prepare.v1') {
            return match ($arguments['operation'] ?? null) {
                'save_departure' => 'travel.departures.manage',
                'save_passenger' => 'travel.passengers.manage',
                'save_room', 'save_cost_component', 'save_allotment' => 'travel.tour-load.manage',
                'update_commission', 'decide_commission' => 'travel.commissions.manage',
                'close_reminder' => 'travel.reminders.manage',
                default => 'use-assistant',
            };
        }
        return match (true) {
            $actionName === 'payment.allocate_deposit.v1' => 'travel.payments.manage',
            str_starts_with($actionName, 'booking.') => 'travel.bookings.manage',
            in_array($actionName, ['package.create.v1', 'package.update.v1'], true) => 'travel.packages.manage',
            str_starts_with($actionName, 'package.') => 'travel.packages.view',
            $actionName === 'travel.enquiry.save.v1' => 'travel.enquiries.manage',
            $actionName === 'travel.traveller.save.v1' => 'travel.travellers.manage',
            $actionName === 'payment.record_receipt.v1' => 'travel.payments.manage',
            str_starts_with($actionName, 'leave.') => 'hr.leave.manage',
            str_starts_with($actionName, 'claim.') => 'hr.claims.manage',
            str_starts_with($actionName, 'payroll.') => 'hr.payroll.manage',
            default => 'use-assistant',
        };
    }

    private function riskFor(string $actionName, array $arguments = []): string
    {
        return match ($actionName) {
            'booking.confirm.v1', 'payment.record_receipt.v1', 'payment.allocate_deposit.v1', 'payroll.line.save.v1' => 'HIGH',
            'booking.share_quote_whatsapp.v1' => 'EXTERNAL_COMMUNICATION',
            'travel.workflow.prepare.v1' => in_array($arguments['operation'] ?? null, ['save_passenger', 'save_departure', 'decide_commission'], true) ? 'HIGH' : 'STANDARD',
            default => 'STANDARD',
        };
    }
}
