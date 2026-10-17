<?php

namespace App\Services\Assistant;

use App\Models\User;

final readonly class AssistantActor
{
    public function __construct(public User $user, public string $companyId, public string $role) {}
}
