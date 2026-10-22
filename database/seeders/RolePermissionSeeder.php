<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $permissions = [
                'use-assistant' => 'Use Atlas Assistant',
                'view-financial-ledger' => 'View financial ledger',
                'manage-financial-ledger' => 'Manage financial ledger',
                'override-commission' => 'Override commission',
                'manage-visa-pipeline' => 'Manage visa pipeline',
            ];
            foreach ($permissions as $name => $label) {
                Permission::query()->firstOrCreate(['name' => $name], ['display_name' => $label]);
            }

            $rolePermissions = [
                'OWNER' => array_keys($permissions),
                'ADMIN' => array_keys($permissions),
                'ACCOUNTANT' => ['use-assistant', 'view-financial-ledger', 'manage-financial-ledger', 'manage-visa-pipeline'],
                'CLERK' => ['use-assistant', 'manage-visa-pipeline'],
                'VIEWER' => ['use-assistant'],
            ];
            foreach ($rolePermissions as $name => $abilities) {
                $role = Role::query()->firstOrCreate(['name' => $name], ['display_name' => ucfirst(strtolower($name))]);
                $role->permissions()->syncWithoutDetaching(Permission::query()->whereIn('name', $abilities)->pluck('id'));
                DB::table('User')->whereNull('role_id')->where('role', $name)->update(['role_id' => $role->id]);
            }
        });
    }
}
