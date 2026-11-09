<?php

namespace App\Policies;

use App\Models\User;
use App\Services\Auth\AgencyAccess;

final class AtlasAccessPolicy
{
    public function allows(User $user, string $ability): bool
    {
        $companyId = request()->attributes->get('atlas.company')?->id
            ?? (request()->hasSession() ? request()->session()->get('atlas_account_book_id') : null);

        return is_string($companyId) && app(AgencyAccess::class)->allows($user, $companyId, $ability);
    }
}
