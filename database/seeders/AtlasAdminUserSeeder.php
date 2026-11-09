<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Services\Auth\UserIdentityProtection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AtlasAdminUserSeeder extends Seeder
{
    private const EMAIL = 'ariff@jazaria.ai';

    // Cost-12 bcrypt hash of the local bootstrap password; never store the plaintext in source control.
    private const INITIAL_PASSWORD_HASH = '$2y$12$44JsiAYsWTJqtp38Oe1UT.q0IX2RDabs2MD9E3xJ4AWZW04AGVIIG';

    public function run(): void
    {
        $company = DB::table('AccountBook')->where('code', AtlasLocalCompanySeeder::COMPANY_CODE)->first(['id']);
        if ($company === null) {
            throw new \RuntimeException('Run AtlasLocalCompanySeeder before AtlasAdminUserSeeder.');
        }

        DB::transaction(function () use ($company): void {
            app(UserIdentityProtection::class)->lockForSeeding();
            $now = now();
            $user = DB::table('User')->whereIn('accountBookId', DB::table('AccountBook')->where('code', AtlasLocalCompanySeeder::COMPANY_CODE)->select('id'))->whereRaw('LOWER("email") = ?', [self::EMAIL])->first(['id', 'passwordHash']);
            $userId = $user?->id ?? (string) Str::uuid();
            $roleId = Role::query()->where('accountBookId', $company->id)->where('name', 'ADMIN')->sole()->id;
            $values = [
                'email' => self::EMAIL,
                'name' => 'Ariff',
                'role' => 'ADMIN',
                'accountBookId' => $company->id,
                'active' => true,
                'updatedAt' => $now,
            ];

            if ($user === null) {
                DB::table('User')->insert([
                    'id' => $userId,
                    ...$values,
                    'passwordHash' => self::INITIAL_PASSWORD_HASH,
                    'createdAt' => $now,
                ]);
            } else {
                DB::table('User')->where('id', $userId)->update($values);
            }

            $membership = DB::table('AtlasCompanyMembership')
                ->where('accountBookId', $company->id)->where('userId', $userId)->first(['id']);
            if ($membership === null) {
                DB::table('AtlasCompanyMembership')->insert([
                    'id' => (string) Str::uuid(), 'accountBookId' => $company->id,
                    'userId' => $userId, 'role' => 'ADMIN', 'role_id' => $roleId, 'active' => true, 'createdAt' => $now,
                ]);
            } else {
                DB::table('AtlasCompanyMembership')->where('id', $membership->id)
                    ->update(['role' => 'ADMIN', 'role_id' => $roleId, 'active' => true]);
            }
        });

        $this->command?->info('The local Atlas admin login is ready. The password is stored as a hash.');
    }
}
