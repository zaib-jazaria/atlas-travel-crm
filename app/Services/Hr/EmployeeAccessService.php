<?php

namespace App\Services\Hr;

use App\Services\Auth\UserIdentityProtection;
use Illuminate\Support\Facades\DB;

class EmployeeAccessService
{
    public function disable(string $companyId, ?string $userId): void
    {
        if ($userId === null) {
            return;
        }

        DB::transaction(function () use ($companyId, $userId): void {
            $identities = app(UserIdentityProtection::class);
            $identities->lockCompany($companyId);
            $identity = $identities->lockForAgencyUpdate($userId);
            abort_unless($identity->accountBookId === $companyId, 422, 'The linked login must be owned by this agency.');
            $membership = DB::table('AtlasCompanyMembership')->where('userId', $userId)
                ->where('accountBookId', $companyId)->lockForUpdate()->first();
            abort_unless($membership, 422, 'The linked login must belong to this agency.');
            DB::table('AtlasCompanyMembership')->where('id', $membership->id)->update(['active' => false]);
            if (! DB::table('AtlasCompanyMembership')->where('userId', $userId)->where('accountBookId', '!=', $companyId)->exists()) {
                DB::table('User')->where('id', $userId)->update(['active' => false]);
                DB::table('AtlasUserInvitation')->where('userId', $userId)->whereNull('acceptedAt')->delete();
            }
        });
    }
}
