<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformOwnerAccessService
{
    public function __construct(private UserIdentityProtection $identities) {}

    public function changeAccess(string $userId, bool $enabled, string $actorIdentity): void
    {
        // OS console access does not verify the target identity or invalidate its sessions.
        // Until a separately reviewed enrollment process exists, promotion must fail closed.
        if ($enabled) {
            throw ValidationException::withMessages(['user' => 'Platform Owner grants are disabled until independently verified enrollment, credential rotation and session/token invalidation are implemented.']);
        }
        DB::transaction(function () use ($userId, $enabled, $actorIdentity): void {
            $user = $this->identities->lockUser($userId);
            $previous = $user->getAttribute('is_platform_owner') === true;
            DB::table('User')->where('id', $user->id)->update(['is_platform_owner' => $enabled]);
            DB::table('platform_access_audits')->insert([
                'id' => (string) Str::uuid(), 'target_user_id' => $user->id,
                'previous_value' => $previous, 'new_value' => $enabled,
                'action' => $enabled ? 'grant' : 'revoke', 'source' => 'console:platform-owner:access',
                'actor_user_id' => null, 'actor_identity' => $actorIdentity, 'created_at' => now(),
            ]);
        });
    }
}
