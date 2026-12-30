<?php

namespace Database\Seeders;

use App\Services\Auth\UserIdentityProtection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production', 'staging')) {
            $this->call(PlatformOwnerSeeder::class);

            return;
        }

        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('The default Atlas seeder is for local and test databases only.');
        }

        DB::transaction(function (): void {
            app(UserIdentityProtection::class)->lockForSeeding();
            $this->call([
                AtlasLocalCompanySeeder::class,
                RolePermissionSeeder::class,
                AtlasAdminUserSeeder::class,
                AtlasFinanceDefaultsSeeder::class,
                AtlasCompanySettingsSeeder::class,
                AtlasHrDefaultsSeeder::class,
                AtlasHrDemoDataSeeder::class,
                AtlasTravelFinanceDemoDataSeeder::class,
            ]);
        });
    }
}
