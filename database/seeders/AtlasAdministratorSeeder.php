<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Services\Auth\UserIdentityProtection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AtlasAdministratorSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            app(UserIdentityProtection::class)->lockForSeeding();
            $user = DB::table('User')->whereIn('accountBookId', DB::table('AccountBook')->where('code', AtlasLocalCompanySeeder::COMPANY_CODE)->select('id'))->whereRaw('LOWER("email") = ?', ['admin@atlascrm.com'])->first(['id', 'accountBookId']);
            if ($user === null) {
                return;
            }
            $role = Role::query()->where('accountBookId', $user->accountBookId)->where('name', 'ADMIN')->sole();
            DB::table('User')->where('id', $user->id)->update(['updatedAt' => now()]);
            if ($user->accountBookId) {
                $membership = DB::table('AtlasCompanyMembership')->where('userId', $user->id)->where('accountBookId', $user->accountBookId)->first(['id']);
                if ($membership) {
                    DB::table('AtlasCompanyMembership')->where('id', $membership->id)->update(['role' => 'ADMIN', 'role_id' => $role->id, 'active' => true]);
                } else {
                    DB::table('AtlasCompanyMembership')->insert(['id' => (string) Str::uuid(), 'userId' => $user->id,
                        'accountBookId' => $user->accountBookId, 'role' => 'ADMIN', 'role_id' => $role->id, 'active' => true, 'createdAt' => now()]);
                }
            }
        });
    }
}
