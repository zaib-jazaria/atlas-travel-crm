<?php

namespace Database\Seeders;

use App\Services\Auth\AgencyRoleProvisioner;
use App\Services\Auth\UserIdentityProtection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            app(UserIdentityProtection::class)->lockForSeeding();
            foreach (DB::table('AccountBook')->orderBy('id')->pluck('id') as $companyId) {
                app(AgencyRoleProvisioner::class)->provision($companyId);
            }
            $this->call(AtlasAdministratorSeeder::class);
        });
    }
}
