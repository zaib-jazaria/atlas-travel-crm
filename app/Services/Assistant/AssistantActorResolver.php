<?php

namespace App\Services\Assistant;

use App\Models\Role;
use App\Models\User;
use App\Support\AccessPermissions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class AssistantActorResolver
{
    public function resolve(string $userId, string $companyId): AssistantActor
    {
        $user = User::query()->where('id', $userId)->where('active', true)->first();
        $company = DB::table('AccountBook')->where('id', $companyId)->where('active', true)->exists();
        if (! $user || ! $company) {
            throw new AccessDeniedHttpException('Assistant access is no longer available.');
        }
        if ($user->accountBookId === $companyId) {
            $role = (string) $user->role;
        } else {
            $role = (string) DB::table('AtlasCompanyMembership')->where('userId', $userId)->where('accountBookId', $companyId)
                ->where('active', true)->value('role');
            if ($role === '') {
                throw new AccessDeniedHttpException('Assistant access is no longer available.');
            }
        }

        $permissions = null;
        if (array_key_exists('role_id', $user->getAttributes())) {
            $assignedRole = $user->accountBookId === $companyId ? $user->assignedRole
                : Role::query()->where('name', AccessPermissions::roleName($role))->first();
            $permissions = $assignedRole?->permissions()->pluck('permissions.name')->all() ?? [];
            if (in_array($assignedRole?->name, ['TICKETING', 'HR'], true)) {
                $role = 'ADMIN';
            }
            if (! in_array('use-assistant', $permissions, true)) {
                throw new AccessDeniedHttpException('Assistant access is no longer available.');
            }
        }

        return new AssistantActor($user, $companyId, $role, $permissions);
    }
}
