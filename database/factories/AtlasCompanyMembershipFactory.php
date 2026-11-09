<?php

namespace Database\Factories;

use App\Models\AtlasCompanyMembership;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<AtlasCompanyMembership> */
class AtlasCompanyMembershipFactory extends Factory
{
    public function definition(): array
    {
        // Callers must supply existing userId, accountBookId and same-agency role_id.
        return ['id' => (string) Str::uuid(), 'role' => 'VIEWER', 'active' => true, 'createdAt' => now()];
    }
}
