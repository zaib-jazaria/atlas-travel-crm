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
        DB::transaction(function (): void {
            foreach (AccessPermissions::all() as $name => $label) {
                Permission::query()->firstOrCreate(['name' => $name], ['display_name' => $label]);
            }
            foreach (['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER'] as $name) {
                $role = Role::query()->firstOrCreate(['name' => $name], ['display_name' => ucfirst(strtolower($name)), 'access_profile' => $name]);
                $permissions = Permission::query();
                if (! in_array($name, ['OWNER', 'ADMIN'], true)) {
                    $permissions->whereIn('name', AccessPermissions::forProfile($name));
                }
                $role->permissions()->syncWithoutDetaching($permissions->pluck('id'));
                DB::table('User')->whereNull('role_id')->where('role', $name)->update(['role_id' => $role->id]);
            }
        });
        $this->call(AtlasAdministratorSeeder::class);
    }
}
