<?php

namespace App\Services\Auth;

use App\Models\AtlasCompanyMembership;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AgencyAccess
{
    /** Eligible identities are proved by membership and its same-agency role, never the primary-company hint. */
    public function users(string $companyId, string $alias = 'User'): Builder
    {
        return DB::table($alias === 'User' ? 'User' : 'User as '.$alias)->where($alias.'.active', true)
            ->where($alias.'.accountBookId', $companyId)->where($alias.'.is_platform_owner', false)
            ->whereIn($alias.'.id', $this->userIds($companyId));
    }

    public function staff(string $companyId): Builder
    {
        return $this->users($companyId)->whereIn('User.id', $this->userIds($companyId)->where('agency_role.name', '!=', 'VIEWER'));
    }

    public function userIds(string $companyId, bool $activeOnly = true): Builder
    {
        return DB::table('AtlasCompanyMembership as agency_membership')
            ->join('User as agency_identity', function ($join): void {
                $join->on('agency_identity.id', '=', 'agency_membership.userId')
                    ->on('agency_identity.accountBookId', '=', 'agency_membership.accountBookId');
            })->where('agency_identity.is_platform_owner', false)
            ->join('roles as agency_role', function ($join): void {
                $join->on('agency_role.id', '=', 'agency_membership.role_id')
                    ->on('agency_role.accountBookId', '=', 'agency_membership.accountBookId');
            })->join('AccountBook as agency', 'agency.id', '=', 'agency_membership.accountBookId')
            ->where('agency_membership.accountBookId', $companyId)
            ->when($activeOnly, fn (Builder $query) => $query->where('agency_membership.active', true))
            ->where('agency.active', true)->select('agency_membership.userId');
    }

    public function membership(User $user, string $companyId): ?AtlasCompanyMembership
    {
        if (! $user->active || ! User::query()->whereKey($user->id)->where('active', true)->where('accountBookId', $companyId)->where('is_platform_owner', false)->exists()
            || ! DB::table('AccountBook')->where('id', $companyId)->where('active', true)->exists()) {
            return null;
        }

        return AtlasCompanyMembership::query()->where('userId', $user->id)->where('accountBookId', $companyId)
            ->where('active', true)->first();
    }

    public function role(User $user, string $companyId): ?Role
    {
        $membership = $this->membership($user, $companyId);

        return $membership ? Role::query()->where('accountBookId', $companyId)->find($membership->role_id) : null;
    }

    /** @return list<string> */
    public function permissions(Role $role): array
    {
        return $role->permissions()->where('permissions.accountBookId', $role->accountBookId)->pluck('permissions.name')->all();
    }

    public function allows(User $user, string $companyId, string $permission): bool
    {
        $role = $this->role($user, $companyId);

        return $role !== null && in_array($permission, $this->permissions($role), true);
    }
}
