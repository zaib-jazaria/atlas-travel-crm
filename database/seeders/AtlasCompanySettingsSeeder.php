<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AtlasCompanySettingsSeeder extends Seeder
{
    public function run(): void
    {
        $company = DB::table('AccountBook')->where('code', AtlasLocalCompanySeeder::COMPANY_CODE)->first(['id']);
        $owner = DB::table('User')->whereIn('accountBookId', DB::table('AccountBook')->where('code', AtlasLocalCompanySeeder::COMPANY_CODE)->select('id'))->whereRaw('LOWER("email") = ?', ['ariff@jazaria.ai'])->first(['id']);
        if ($company === null || $owner === null) {
            throw new \RuntimeException('Run AtlasLocalCompanySeeder and AtlasAdminUserSeeder before AtlasCompanySettingsSeeder.');
        }

        DB::transaction(function () use ($company, $owner): void {
            $now = now();
            $branchIds = DB::table('AtlasBranch')->where('accountBookId', $company->id)->where('active', true)->pluck('id')->all();
            $existing = DB::table('AtlasCompanySettings')->where('accountBookId', $company->id)->first(['id']);
            $settings = [
                'baseCurrency' => 'MYR',
                'enabledCurrencies' => json_encode(['MYR', 'USD', 'EUR', 'SGD'], JSON_THROW_ON_ERROR),
                'branchIds' => json_encode($branchIds, JSON_THROW_ON_ERROR),
                'updatedById' => $owner->id,
                'updatedAt' => $now,
            ];
            if ($existing === null) {
                DB::table('AtlasCompanySettings')->insert([
                    'id' => (string) Str::uuid(), 'accountBookId' => $company->id,
                    ...$settings, 'createdAt' => $now,
                ]);
            }

        });

        $this->command?->info('Local Atlas company settings are ready.');
    }
}
