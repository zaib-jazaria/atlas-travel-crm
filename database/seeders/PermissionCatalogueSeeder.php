<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class PermissionCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        // The agency-scoped catalogue refresh is additive and preserves existing grants.
        $this->call(RolePermissionSeeder::class);
    }
}
