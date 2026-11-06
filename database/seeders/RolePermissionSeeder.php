<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Support\AccessPermissions;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        if (Role::query()->whereIn('name', array_keys(AccessPermissions::roles()))->count() === count(AccessPermissions::roles())) {
            $this->call(PermissionCatalogueSeeder::class);
            $this->call(AtlasAdministratorSeeder::class);

            return;
        }

        DB::transaction(function (): void {
            $catalogue = AccessPermissions::all();
            foreach ($catalogue as $name => $label) {
                Permission::query()->updateOrCreate(['name' => $name], ['display_name' => $label]);
            }
            $existingRoles = Role::query()->get()->keyBy('id');
            $roles = [];
            foreach (AccessPermissions::roles() as $name => $label) {
                $role = Role::query()->updateOrCreate(['name' => $name], ['display_name' => $label]);
                $role->permissions()->sync(Permission::query()->whereIn('name', AccessPermissions::forProfile($name))->pluck('id'));
                $roles[$name] = $role;
            }
            foreach (DB::table('User')->get(['id', 'role', 'role_id']) as $user) {
                $oldRole = $existingRoles->get($user->role_id);
                $name = AccessPermissions::roleName($oldRole?->name ?? $user->role);
                DB::table('User')->where('id', $user->id)->update(['role_id' => $roles[$name]->id]);
            }
            Role::query()->whereNotIn('name', array_keys(AccessPermissions::roles()))->delete();
            Permission::query()->whereNotIn('name', array_keys($catalogue))->delete();
            $this->call(AtlasAdministratorSeeder::class);
        });
    }
}
