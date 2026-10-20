<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class AtlasAdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $email = strtolower(trim((string) config('atlas.seed_admin.email')));
        $password = config('atlas.seed_admin.password');
        $requestedCompanyId = config('atlas.seed_admin.account_book_id');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Set a valid ATLAS_SEED_ADMIN_EMAIL before running this seeder.');
        }

        if (! is_string($password) || mb_strlen($password) < 12) {
            throw new InvalidArgumentException('Set ATLAS_SEED_ADMIN_PASSWORD to a password of at least 12 characters.');
        }

        $companies = DB::table('AccountBook')
            ->where('active', true)
            ->when(is_string($requestedCompanyId) && $requestedCompanyId !== '', fn ($query) => $query->where('id', $requestedCompanyId))
            ->orderBy('name')
            ->get(['id']);

        if ($companies->isEmpty()) {
            throw new InvalidArgumentException('No active company matched the configured admin company. Create or activate a company before seeding the admin user.');
        }

        if ($companies->count() > 1) {
            throw new InvalidArgumentException('More than one active company exists. Set ATLAS_SEED_ADMIN_ACCOUNT_BOOK_ID to choose where the admin account should be assigned.');
        }

        $accountBookId = (string) $companies->first()->id;
        $name = trim((string) config('atlas.seed_admin.name'));
        if ($name === '') {
            $name = Str::title(str_replace(['.', '_', '-'], ' ', strstr($email, '@', true) ?: 'Atlas Admin'));
        }

        DB::transaction(function () use ($email, $password, $name, $accountBookId): void {
            $user = DB::table('User')->where('email', $email)->lockForUpdate()->first(['id']);
            $userId = $user?->id ?? (string) Str::uuid();
            $timestamp = now();
            $values = [
                'email' => $email,
                'passwordHash' => Hash::make($password),
                'name' => $name,
                'role' => 'OWNER',
                'accountBookId' => $accountBookId,
                'active' => true,
                'updatedAt' => $timestamp,
            ];

            if ($user === null) {
                DB::table('User')->insert(['id' => $userId, ...$values, 'createdAt' => $timestamp]);
            } else {
                DB::table('User')->where('id', $userId)->update($values);
            }

            $membership = DB::table('AtlasCompanyMembership')
                ->where('accountBookId', $accountBookId)
                ->where('userId', $userId)
                ->first(['id']);

            if ($membership === null) {
                DB::table('AtlasCompanyMembership')->insert([
                    'id' => (string) Str::uuid(),
                    'accountBookId' => $accountBookId,
                    'userId' => $userId,
                    'role' => 'OWNER',
                    'active' => true,
                    'createdAt' => $timestamp,
                ]);
            } else {
                DB::table('AtlasCompanyMembership')
                    ->where('id', $membership->id)
                    ->update(['role' => 'OWNER', 'active' => true]);
            }
        });

        $this->command?->info('Atlas owner account was created or updated. The password was stored as a hash.');
    }
}
