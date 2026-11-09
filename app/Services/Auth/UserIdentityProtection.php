<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;

class UserIdentityProtection
{
    /**
     * Identity workflows lock company, sorted users, employee, membership, then invitation.
     * A workflow may omit levels but must not acquire an earlier level afterwards.
     */
    public function lockCompany(string $companyId): void
    {
        $this->requireTransaction();
        DB::table('AccountBook')->where('id', $companyId)->lockForUpdate()->firstOrFail();
    }

    /** @param array<int, string|null> $userIds */
    public function lockUsers(array $userIds): void
    {
        $this->requireTransaction();
        $userIds = array_values(array_unique(array_filter($userIds, fn (?string $id): bool => $id !== null)));
        sort($userIds, SORT_STRING);
        foreach ($userIds as $userId) {
            $this->lockUser($userId);
        }
    }

    /** Reject identity-writing legacy seeders before their first write. */
    public function lockForSeeding(): void
    {
        $this->requireTransaction();
        if (Schema::hasTable('AccountBook')) {
            $companyIds = DB::table('AccountBook')->pluck('id')->all();
            sort($companyIds, SORT_STRING);
            foreach ($companyIds as $companyId) {
                $this->lockCompany($companyId);
            }
        }
        $userIds = User::query()->pluck('id')->all();
        sort($userIds, SORT_STRING);
        foreach ($userIds as $userId) {
            if ($this->lockUser($userId)->getAttribute('is_platform_owner') === true) {
                throw new RuntimeException('Legacy identity seeders cannot run while any Platform Owner identity exists. No seeder changes were applied.');
            }
        }
    }

    public function lockUser(string $userId, ?string $companyId = null): User
    {
        $this->requireTransaction();

        return User::query()->whereKey($userId)
            ->when($companyId !== null, fn ($query) => $query->where('accountBookId', $companyId))
            ->lockForUpdate()->firstOrFail();
    }

    public function lockForAgencyUpdate(string $userId, ?string $companyId = null): User
    {
        $user = $this->lockUser($userId, $companyId);
        abort_if($user->getAttribute('is_platform_owner') === true, 403,
            'Platform Owner identities cannot be managed through agency administration.');

        return $user;
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Global identity updates require an active transaction.');
        }
    }
}
