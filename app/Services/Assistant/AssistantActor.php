<?php

namespace App\Services\Assistant;

use App\Models\User;

final readonly class AssistantActor
{
    /** @param list<string>|null $permissions */
    public function __construct(public User $user, public string $companyId, public string $role, public ?array $permissions = null) {}

    public function allowsPermission(string $permission): bool
    {
        return $this->permissions === null || in_array($permission, $this->permissions, true)
            || (str_ends_with($permission, '.view') && in_array(substr($permission, 0, -5).'.manage', $this->permissions, true));
    }
}
