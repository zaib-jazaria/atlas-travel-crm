<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('The default Atlas seeder is for local and test databases only.');
        }

        $this->call([
            RolePermissionSeeder::class,
            AtlasLocalCompanySeeder::class,
            AtlasAdminUserSeeder::class,
            AtlasFinanceDefaultsSeeder::class,
            AtlasCompanySettingsSeeder::class,
            AtlasHrDefaultsSeeder::class,
            AtlasHrDemoDataSeeder::class,
            AtlasTravelFinanceDemoDataSeeder::class,
        ]);
    }
}
