<?php

namespace Database\Seeders;

use App\Services\Auth\PlatformOwnerBootstrap;
use Illuminate\Database\Seeder;

class PlatformOwnerSeeder extends Seeder
{
    public function run(PlatformOwnerBootstrap $bootstrap): void
    {
        $bootstrap->provision(
            (string) getenv('ATLAS_PLATFORM_OWNER_DATABASE'),
            (string) getenv('ATLAS_PLATFORM_OWNER_NAME'),
            (string) getenv('ATLAS_PLATFORM_OWNER_EMAIL'),
            (string) getenv('ATLAS_PLATFORM_OWNER_PASSWORD'),
            seeding: true,
        );
    }
}
