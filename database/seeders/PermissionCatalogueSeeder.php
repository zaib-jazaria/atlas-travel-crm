<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Support\AccessPermissions;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PermissionCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (AccessPermissions::all() as $name => $label) {
                $permission = Permission::query()->updateOrCreate(['name' => $name], ['display_name' => $label]);
                if ($permission->wasRecentlyCreated && ($previousGrant = AccessPermissions::previousGrant($name)) !== null) {
                    $permission->roles()->syncWithoutDetaching(Role::query()
                        ->whereHas('permissions', fn ($query) => $query->where('permissions.name', $previousGrant))->pluck('id'));
                }
            }

            Permission::query()->whereIn('name', ['users.view', 'users.manage'])->delete();
            Role::query()->firstOrCreate(['name' => 'ADMIN'], ['display_name' => 'Admin'])
                ->permissions()->sync(Permission::query()->pluck('id'));
        });
    }
}
