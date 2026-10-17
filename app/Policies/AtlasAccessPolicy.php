<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Resolves a permission against the active company membership, never a client-supplied role. */
final class AtlasAccessPolicy
{
    /** @var array<string, list<string>> */
    private const ROLES = [
        'use-assistant' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK', 'VIEWER'],
        'view-financial-ledger' => ['OWNER', 'ADMIN', 'ACCOUNTANT'],
        'manage-financial-ledger' => ['OWNER', 'ADMIN', 'ACCOUNTANT'],
        'override-commission' => ['OWNER', 'ADMIN'],
        'manage-visa-pipeline' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'],
    ];

    public function allows(User $user, string $ability): bool
    {
        $allowedRoles = self::ROLES[$ability] ?? [];
        if ($allowedRoles === [] || ! $user->active) {
            return false;
        }
        $companyId = request()->session()->get('atlas_account_book_id', $user->accountBookId);
        if (! is_string($companyId) || $companyId === '') {
            return false;
        }
        if ($user->accountBookId === $companyId) {
            return in_array($user->role, $allowedRoles, true);
        }

        $membershipRole = DB::table('AtlasCompanyMembership')->where('userId', $user->id)
            ->where('accountBookId', $companyId)->where('active', true)->value('role');

        return is_string($membershipRole) && in_array($membershipRole, $allowedRoles, true);
    }
}
