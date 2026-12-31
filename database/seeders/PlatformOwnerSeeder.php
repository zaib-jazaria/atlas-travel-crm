<?php

namespace Database\Seeders;

use App\Services\Auth\PlatformOwnerBootstrap;
use Illuminate\Database\Seeder;

class PlatformOwnerSeeder extends Seeder
{
    public function run(PlatformOwnerBootstrap $bootstrap): void
    {
        $bootstrap->provision(
            (string) config('atlas.platform_owner.database'),
            (string) config('atlas.platform_owner.name'),
            (string) config('atlas.platform_owner.email'),
            (string) config('atlas.platform_owner.password'),
            seeding: true,
        );
    }
}
