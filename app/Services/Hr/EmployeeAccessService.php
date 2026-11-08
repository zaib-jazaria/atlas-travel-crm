<?php

namespace App\Services\Hr;

use Illuminate\Support\Facades\DB;

class EmployeeAccessService
{
    public function disable(?string $userId): void
    {
        if ($userId === null) {
            return;
        }

        DB::table('User')->where('id', $userId)->update(['active' => false]);
        DB::table('AtlasCompanyMembership')->where('userId', $userId)->update(['active' => false]);
        DB::table('AtlasUserInvitation')->where('userId', $userId)->whereNull('acceptedAt')->delete();
    }
}
