<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\Auth\AgencyAccess;
use App\Support\AccessPermissions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class AssistantActorResolver
{
    /** Reject inconsistent parent links before any execution or failure handler can write to a different conversation. */
    public function assertProposalContext(object $proposal): void
    {
        $valid = DB::table('atlas_ai_conversations as conversation')
            ->join('atlas_ai_messages as message', 'message.conversation_id', '=', 'conversation.id')
            ->where('conversation.id', $proposal->conversation_id)->where('conversation.account_book_id', $proposal->account_book_id)
            ->where('conversation.user_id', $proposal->requesting_user_id)->where('message.id', $proposal->message_id)->exists();
        if ($valid && $proposal->task_id !== null) {
            $valid = DB::table('atlas_ai_tasks')->where('id', $proposal->task_id)->where('account_book_id', $proposal->account_book_id)
                ->where('conversation_id', $proposal->conversation_id)->where('requesting_user_id', $proposal->requesting_user_id)->exists();
        }
        abort_unless($valid, 403, 'The assistant proposal does not belong to its agency conversation.');
    }

    public function resolve(string $userId, string $companyId): AssistantActor
    {
        $user = User::query()->whereKey($userId)->where('active', true)->first();
        $access = app(AgencyAccess::class);
        $role = $user ? $access->role($user, $companyId) : null;
        if (! $user || ! $role) {
            throw new AccessDeniedHttpException('Assistant access is no longer available.');
        }
        $permissions = $access->permissions($role);
        if (! in_array('use-assistant', $permissions, true)) {
            throw new AccessDeniedHttpException('Assistant access is no longer available.');
        }
        $legacyRole = in_array($role->name, ['TICKETING', 'HR'], true) ? 'ADMIN' : AccessPermissions::legacyRole($role->name);

        return new AssistantActor($user, $companyId, $legacyRole, $permissions);
    }
}
