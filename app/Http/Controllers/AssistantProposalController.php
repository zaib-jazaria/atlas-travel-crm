<?php

namespace App\Http\Controllers;

use App\Jobs\ExecuteAssistantProposal;
use App\Services\Assistant\AssistantActionRegistry;
use App\Services\Assistant\AssistantActor;
use App\Services\Assistant\AssistantActorResolver;
use App\Services\Assistant\CanonicalProposal;
use App\Services\Hr\ClaimWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AssistantProposalController extends Controller
{
    public function __construct(private AssistantActionRegistry $actions) {}

    public function leaveOptions(Request $request, string $proposal): JsonResponse
    {
        $actor = $this->actor($request);
        $row = $this->proposal($request, $proposal);
        abort_unless($row->action_name === 'leave.apply.v1', 404);
        abort_unless(in_array($row->status, ['NEEDS_INPUT', 'READY_FOR_REVIEW'], true), 409);
        abort_if(now()->greaterThan($row->expires_at), 410, 'This proposal expired. Create a new request.');
        $this->actions->get($row->action_name)->authorize($actor, []);
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('employmentStatus', 'ACTIVE');
        if (! in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)) {
            $employees->where('userId', $actor->user->id);
        }
        $settings = DB::table('AtlasHrSetting')->where('accountBookId', $actor->companyId)->whereIn('key', ['leave-policies', 'leave-approval'])->pluck('data', 'key');
        $policies = is_string($settings['leave-policies'] ?? null) ? json_decode($settings['leave-policies'], true) : ($settings['leave-policies'] ?? []);
        $approval = is_string($settings['leave-approval'] ?? null) ? json_decode($settings['leave-approval'], true) : ($settings['leave-approval'] ?? []);

        return response()->json(['employees' => $employees->orderBy('fullName')->get(['id', 'fullName', 'employeeNo']),
            'policies' => collect($policies['policies'] ?? [])->filter(fn ($policy) => ($policy['enabled'] ?? true) !== false)->pluck('name')->values(),
            'reason_required' => (bool) ($approval['requireReason'] ?? false)]);
    }

    public function claimOptions(Request $request, string $proposal): JsonResponse
    {
        $actor = $this->actor($request);
        $row = $this->editableClaim($request, $proposal);
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('employmentStatus', 'ACTIVE');
        if (! in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)) {
            $employees->where('userId', $actor->user->id);
        }
        $workflow = app(ClaimWorkflowService::class);
        $general = $workflow->setting($actor->companyId, 'claims-general');

        return response()->json(['employees' => $employees->orderBy('fullName')->get(['id', 'fullName', 'employeeNo']),
            'categories' => collect($general['categories'] ?? [])->filter(fn ($category) => ($category['enabled'] ?? true) !== false)->pluck('name')->values(),
            'receipt_required' => (bool) ($general['requireAttachment'] ?? false), 'mileage_enabled' => (bool) ($general['mileageEnabled'] ?? false),
            'mileage_category' => $general['mileageCategory'] ?? null, 'mileage_rate' => $general['mileageRate'] ?? null,
            'custom_fields' => collect($workflow->setting($actor->companyId, 'claims-custom-fields')['fields'] ?? [])
                ->filter(fn ($field) => ($field['enabled'] ?? true) !== false)->values()]);
    }

    public function payrollOptions(Request $request, string $proposal): JsonResponse
    {
        $actor = $this->actor($request);
        $row = $this->proposal($request, $proposal);
        abort_unless($row->action_name === 'payroll.line.save.v1', 404);
        abort_unless(in_array($row->status, ['NEEDS_INPUT', 'READY_FOR_REVIEW'], true), 409);
        abort_if(now()->greaterThan($row->expires_at), 410, 'This proposal expired. Create a new request.');
        $this->actions->get($row->action_name)->authorize($actor, []);

        return response()->json([
            'periods' => DB::table('AtlasPayrollRun')->where('accountBookId', $actor->companyId)
                ->where('status', 'DRAFT')->orderByDesc('year')->orderByDesc('month')->get(['id', 'year', 'month']),
            'employees' => DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)
                ->where('employmentStatus', 'ACTIVE')->orderBy('fullName')->get(['id', 'fullName', 'employeeNo']),
        ]);
    }

    public function claimAttachment(Request $request, string $proposal): JsonResponse
    {
        return DB::transaction(function () use ($request, $proposal): JsonResponse {
            $row = $this->editableClaim($request, $proposal, true);
            $message = (object) ['id' => $row->message_id, 'account_book_id' => $row->account_book_id];

            return app(AssistantConversationController::class)->storeAttachment($request, $message, 3072);
        });
    }

    private function editableClaim(Request $request, string $proposal, bool $lock = false): object
    {
        abort_unless(config('assistant.enabled'), 503);
        $row = $this->proposal($request, $proposal, $lock);
        abort_unless($row->action_name === 'claim.apply.v1', 404);
        abort_unless(in_array($row->status, ['NEEDS_INPUT', 'READY_FOR_REVIEW'], true), 409);
        abort_if(now()->greaterThan($row->expires_at), 410, 'This proposal expired. Create a new request.');
        $this->actions->get($row->action_name)->authorize($this->actor($request), []);

        return $row;
    }

    public function update(Request $request, string $proposal): JsonResponse
    {
        return DB::transaction(function () use ($request, $proposal): JsonResponse {
            $actor = $this->actor($request);
            $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'content_hash' => ['required', 'regex:/^[a-f0-9]{64}$/'], 'arguments' => ['required', 'array']]);
            $row = $this->proposal($request, $proposal, true);
            abort_unless($row->requesting_user_id === $actor->user->id, 403);
            $this->assertCurrentRevision($row, $data);
            abort_unless(in_array($row->status, ['NEEDS_INPUT', 'READY_FOR_REVIEW'], true), 422);
            abort_if(now()->greaterThan($row->expires_at), 410, 'This proposal expired. Create a new request.');
            $action = $this->actions->get($row->action_name);
            $action->authorize($actor, $data['arguments']);
            $validated = $action->validate($actor, $data['arguments'], $row->message_id);
            $missing = array_values($validated['_missing_fields'] ?? []);
            $preview = $action->preview($actor, $validated);
            if (! empty($validated['_candidate_selections'])) {
                $preview['candidate_selections'] = array_slice($validated['_candidate_selections'], 0, 10);
            }
            $arguments = array_diff_key($validated, array_flip(['_missing_fields', '_candidate_selections', '_warnings']));
            $fingerprint = $missing === [] ? $action->fingerprint($actor, $arguments) : [];
            $revision = (int) $row->revision + 1;
            $hash = CanonicalProposal::hash(['action_name' => $action->name(), 'schema_version' => (int) $row->schema_version,
                'arguments' => $arguments, 'target_fingerprint' => $fingerprint]);
            DB::table('atlas_ai_proposals')->where('id', $row->id)->update([
                'arguments' => json_encode($arguments), 'preview' => json_encode($preview), 'missing_fields' => json_encode($missing),
                'side_effects' => json_encode($preview['side_effects'] ?? []), 'target_fingerprint' => json_encode($fingerprint),
                'revision' => $revision, 'content_hash' => $hash, 'status' => $missing === [] ? 'READY_FOR_REVIEW' : 'NEEDS_INPUT', 'updated_at' => now(),
            ]);
            if ($row->task_id) {
                $taskStatus = $missing === [] ? 'AWAITING_APPROVAL' : 'NEEDS_INPUT';
                DB::table('atlas_ai_tasks')->where('id', $row->task_id)->update([
                    'status' => $taskStatus, 'supplied_fields' => json_encode($arguments), 'missing_fields' => json_encode($missing),
                    'planned_steps' => json_encode([['action' => $row->action_name, 'status' => $taskStatus]]),
                    'next_step' => $missing === [] ? 'Review the updated proposal and approve it if correct.' : 'Provide the missing information to complete the proposal.',
                    'pause_reason' => $missing === [] ? 'Approval is required before execution.' : 'Information is needed before review.',
                    'updated_at' => now(),
                ]);
            }

            return response()->json(['proposal' => $this->payload($this->proposal($request, $proposal))]);
        }, 3);
    }

    public function approve(Request $request, string $proposal): JsonResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'content_hash' => ['required', 'regex:/^[a-f0-9]{64}$/']]);
        $row = DB::transaction(function () use ($request, $proposal, $data, $actor): object {
            $row = $this->proposal($request, $proposal, true);
            $this->assertCurrentRevision($row, $data);
            if ($row->status === 'NEEDS_INPUT') {
                abort(422, 'Complete all required fields before approving this proposal.');
            }
            abort_unless($row->status === 'READY_FOR_REVIEW', 409, 'This proposal is no longer awaiting review.');
            abort_if(now()->greaterThan($row->expires_at), 410, 'This proposal expired. Create a new request.');
            $arguments = json_decode($row->arguments, true, 32, JSON_THROW_ON_ERROR);
            $action = $this->actions->get($row->action_name);
            $action->authorize($actor, $arguments);
            $validated = $action->validate($actor, $arguments, $row->message_id);
            abort_if(($validated['_missing_fields'] ?? []) !== [], 422, 'Required information changed or is no longer available.');
            $clean = array_diff_key($validated, array_flip(['_missing_fields', '_candidate_selections', '_warnings']));
            abort_unless(CanonicalProposal::hash($clean) === CanonicalProposal::hash($arguments), 409, 'Proposal details changed. Review an updated proposal.');
            $fingerprint = json_decode($row->target_fingerprint ?: '[]', true, 32, JSON_THROW_ON_ERROR);
            abort_unless(CanonicalProposal::hash($action->fingerprint($actor, $arguments)) === CanonicalProposal::hash($fingerprint), 409, 'A target record changed. Create a fresh proposal.');
            $now = now();
            DB::table('atlas_ai_approvals')->insert(['id' => (string) Str::uuid(), 'proposal_id' => $row->id,
                'account_book_id' => $actor->companyId, 'approver_user_id' => $actor->user->id,
                'revision' => $row->revision, 'content_hash' => $row->content_hash, 'decision' => 'APPROVED',
                'decided_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('atlas_ai_proposals')->where('id', $row->id)->update(['status' => 'APPROVED', 'updated_at' => $now]);
            if ($row->task_id) {
                DB::table('atlas_ai_tasks')->where('id', $row->task_id)->update([
                    'status' => 'QUEUED', 'pause_reason' => null, 'next_step' => 'The approved action is queued for execution.', 'updated_at' => $now,
                ]);
            }

            return $row;
        }, 3);
        ExecuteAssistantProposal::dispatch($row->id);

        return response()->json(['proposal_id' => $row->id, 'status' => 'APPROVED']);
    }

    public function reject(Request $request, string $proposal): JsonResponse
    {
        $actor = $this->actor($request);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'content_hash' => ['required', 'regex:/^[a-f0-9]{64}$/']]);
        $row = DB::transaction(function () use ($request, $proposal, $data, $actor): object {
            $row = $this->proposal($request, $proposal, true);
            $this->assertCurrentRevision($row, $data);
            abort_unless($actor->role !== 'VIEWER', 403);
            abort_unless(in_array($row->status, ['NEEDS_INPUT', 'READY_FOR_REVIEW'], true), 409);
            $now = now();
            DB::table('atlas_ai_approvals')->insert(['id' => (string) Str::uuid(), 'proposal_id' => $row->id,
                'account_book_id' => $actor->companyId, 'approver_user_id' => $actor->user->id,
                'revision' => $row->revision, 'content_hash' => $row->content_hash, 'decision' => 'REJECTED',
                'decided_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('atlas_ai_proposals')->where('id', $row->id)->update(['status' => 'REJECTED', 'updated_at' => $now]);
            if ($row->task_id) {
                DB::table('atlas_ai_tasks')->where('id', $row->task_id)->update([
                    'status' => 'REJECTED', 'pause_reason' => 'The proposal was rejected by an authorised user.',
                    'completed_at' => $now, 'updated_at' => $now,
                ]);
            }

            return $row;
        }, 3);

        return response()->json(['proposal_id' => $row->id, 'status' => 'REJECTED']);
    }

    private function actor(Request $request): AssistantActor
    {
        return app(AssistantActorResolver::class)->resolve($request->user()->id, $request->attributes->get('atlas.company')->id);
    }

    private function proposal(Request $request, string $id, bool $lock = false): object
    {
        $query = DB::table('atlas_ai_proposals')->where('id', $id)->where('account_book_id', $request->attributes->get('atlas.company')->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        $row = $query->firstOrFail();
        app(AssistantActorResolver::class)->assertProposalContext($row);
        if (in_array($row->action_name, ['leave.apply.v1', 'leave.decide.v1', 'claim.apply.v1', 'claim.decide.v1', 'payroll.period.open.v1', 'payroll.line.save.v1'], true)) {
            abort_unless($row->requesting_user_id === $request->user()->id, 404);
            abort_unless($request->input('conversation_id') === $row->conversation_id, 403, 'Confirm this proposal in its original conversation.');
        }

        return $row;
    }

    private function assertCurrentRevision(object $row, array $data): void
    {
        abort_unless((int) $row->revision === (int) $data['revision'] && hash_equals($row->content_hash, $data['content_hash']), 409,
            'This proposal changed. Review its latest version before continuing.');
        $arguments = json_decode($row->arguments, true, 32, JSON_THROW_ON_ERROR);
        $fingerprint = json_decode($row->target_fingerprint ?: '[]', true, 32, JSON_THROW_ON_ERROR);
        $hash = CanonicalProposal::hash(['action_name' => $row->action_name, 'schema_version' => (int) $row->schema_version,
            'arguments' => $arguments, 'target_fingerprint' => $fingerprint]);
        abort_unless(hash_equals($row->content_hash, $hash), 409, 'Proposal content failed integrity validation.');
    }

    private function payload(object $row): array
    {
        foreach (['arguments', 'preview', 'missing_fields', 'warnings', 'side_effects'] as $column) {
            $row->{$column} = is_string($row->{$column}) ? json_decode($row->{$column}, true) : $row->{$column};
        }

        return ['id' => $row->id, 'action_name' => $row->action_name, 'status' => $row->status, 'revision' => (int) $row->revision,
            'content_hash' => $row->content_hash, 'arguments' => $row->arguments, 'preview' => $row->preview,
            'missing_fields' => $row->missing_fields, 'warnings' => $row->warnings, 'side_effects' => $row->side_effects, 'expires_at' => $row->expires_at];
    }
}
