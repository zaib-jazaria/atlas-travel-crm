<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AtlasLocalCompanySeeder extends Seeder
{
    public const COMPANY_CODE = 'ATLASLOCAL';

    public function run(): void
    {
        DB::transaction(function (): void {
            $now = now();
            $company = DB::table('AccountBook')->where('code', self::COMPANY_CODE)->first(['id']);
            $companyId = $company?->id ?? (string) Str::uuid();

            if ($company === null) {
                DB::table('AccountBook')->insert([
                    'id' => $companyId,
                    'code' => self::COMPANY_CODE,
                    'name' => 'Zafirah Travel & Tours Sdn Bhd',
                    'baseCurrency' => 'MYR',
                    'fiscalYearStartMonth' => 1,
                    'active' => true,
                    'createdAt' => $now,
                    'updatedAt' => $now,
                ]);
            }

            DB::table('AccountBook')->where('id', $companyId)->update([
                'name' => 'Zafirah Travel & Tours Sdn Bhd',
                'baseCurrency' => 'MYR',
                'active' => true,
                'updatedAt' => $now,
            ]);

            $branch = DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('code', 'HQ')->first(['id']);
            if ($branch === null) {
                DB::table('AtlasBranch')->insert([
                    'id' => (string) Str::uuid(),
                    'accountBookId' => $companyId,
                    'code' => 'HQ',
                    'name' => 'Head Office',
                    'isHeadOffice' => true,
                    'active' => true,
                    'createdAt' => $now,
                    'updatedAt' => $now,
                ]);
            } else {
                DB::table('AtlasBranch')->where('id', $branch->id)->update([
                    'name' => 'Head Office', 'isHeadOffice' => true, 'active' => true, 'updatedAt' => $now,
                ]);
            }

            $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first(['id']);
            if ($profile === null) {
                DB::table('TravelCompanyProfile')->insert([
                    'id' => (string) Str::uuid(),
                    'accountBookId' => $companyId,
                    'name' => 'Zafirah Travel & Tours Sdn Bhd',
                    'registrationType' => 'BRN',
                    'verificationStatus' => 'NEW',
                    'mailingCountry' => 'Malaysia',
                    'createdAt' => $now,
                    'updatedAt' => $now,
                ]);
            }
        });

        $this->command?->info('Local Atlas company and head office are ready.');
    }
}
