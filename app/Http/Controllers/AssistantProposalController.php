<?php

namespace App\Http\Controllers;

use App\Jobs\ExecuteAssistantProposal;
use App\Services\Assistant\AssistantActionRegistry;
use App\Services\Assistant\AssistantActor;
use App\Services\Assistant\CanonicalProposal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AssistantProposalController extends Controller
{
    public function __construct(private AssistantActionRegistry $actions) {}

    public function update(Request $request, string $proposal): JsonResponse
    {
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

        return response()->json(['proposal' => $this->payload($this->proposal($request, $proposal))]);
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

            return $row;
        }, 3);

        return response()->json(['proposal_id' => $row->id, 'status' => 'REJECTED']);
    }

    private function actor(Request $request): AssistantActor
    {
        return new AssistantActor($request->user(), $request->attributes->get('atlas.company')->id, $request->attributes->get('atlas.role'));
    }

    private function proposal(Request $request, string $id, bool $lock = false): object
    {
        $query = DB::table('atlas_ai_proposals')->where('id', $id)->where('account_book_id', $request->attributes->get('atlas.company')->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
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
