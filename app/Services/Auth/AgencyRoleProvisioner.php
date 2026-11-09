<?php

namespace App\Services\Auth;

use App\Models\Permission;
use App\Models\Role;
use App\Support\AccessPermissions;

final class AgencyRoleProvisioner
{
    public function provisionInitialAdmin(string $companyId): Role
    {
        $role = Role::query()->create([
            'accountBookId' => $companyId, 'name' => 'ADMIN', 'display_name' => AccessPermissions::roles()['ADMIN'],
        ]);
        $permissionIds = [];
        foreach (AccessPermissions::all() as $name => $label) {
            $permissionIds[] = Permission::query()->create([
                'accountBookId' => $companyId, 'name' => $name, 'display_name' => $label,
            ])->id;
        }
        $role->permissions()->attach($permissionIds);

        return $role;
    }

    public function provision(string $companyId): void
    {
        foreach (AccessPermissions::all() as $name => $label) {
            $permission = Permission::query()->firstOrCreate(['accountBookId' => $companyId, 'name' => $name], ['display_name' => $label]);
            $previous = AccessPermissions::previousGrant($name);
            if ($permission->wasRecentlyCreated && $previous !== null) {
                $permission->roles()->syncWithoutDetaching(Role::query()->where('accountBookId', $companyId)
                    ->whereHas('permissions', fn ($query) => $query->where('permissions.name', $previous))->pluck('id'));
            }
        }
        foreach (AccessPermissions::roles() as $name => $label) {
            $role = Role::query()->firstOrCreate(['accountBookId' => $companyId, 'name' => $name], ['display_name' => $label]);
            if ($role->wasRecentlyCreated || $name === 'ADMIN') {
                $role->permissions()->syncWithoutDetaching(Permission::query()->where('accountBookId', $companyId)
                    ->whereIn('name', AccessPermissions::forProfile($name))->pluck('id'));
            }
        }
    }
}
