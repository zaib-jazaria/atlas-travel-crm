<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AtlasFinanceDefaultsSeeder extends Seeder
{
    public function run(): void
    {
        $company = DB::table('AccountBook')->where('code', AtlasLocalCompanySeeder::COMPANY_CODE)->first(['id', 'baseCurrency']);
        if ($company === null) {
            throw new \RuntimeException('Run AtlasLocalCompanySeeder before AtlasFinanceDefaultsSeeder.');
        }

        DB::transaction(function () use ($company): void {
            $now = now();
            $accounts = [
                ['1000', 'Cash on hand', 'ASSET'],
                ['1010', 'Operating bank account', 'ASSET'],
                ['1200', 'Accounts receivable', 'ASSET'],
                ['2000', 'Accounts payable', 'LIABILITY'],
                ['2200', 'Customer deposits', 'LIABILITY'],
                ['2100', 'SST payable', 'LIABILITY'],
                ['2110', 'Input tax receivable', 'ASSET'],
                ['3000', 'Retained earnings', 'EQUITY'],
                ['4000', 'Travel sales revenue', 'REVENUE'],
                ['5000', 'Cost of sales', 'EXPENSE'],
            ];

            foreach ($accounts as [$code, $name, $type]) {
                $existing = DB::table('Account')->where('accountBookId', $company->id)->where('code', $code)->first(['id']);
                $values = ['name' => $name, 'type' => $type, 'currency' => $company->baseCurrency, 'active' => true, 'updatedAt' => $now];
                if ($existing === null) {
                    DB::table('Account')->insert([
                        'id' => (string) Str::uuid(), 'accountBookId' => $company->id, 'code' => $code,
                        ...$values, 'parentId' => null, 'taxCodeId' => null, 'createdAt' => $now,
                    ]);
                } else {
                    DB::table('Account')->where('id', $existing->id)->update($values);
                }
            }

            $year = (int) now()->year;
            $fiscalYear = DB::table('FiscalYear')->where('accountBookId', $company->id)->where('year', $year)->first(['id']);
            if ($fiscalYear === null) {
                DB::table('FiscalYear')->insert([
                    'id' => (string) Str::uuid(), 'accountBookId' => $company->id, 'year' => $year,
                    'startDate' => now()->setDate($year, 1, 1)->startOfDay(),
                    'endDate' => now()->setDate($year, 12, 31)->endOfDay(), 'closed' => false,
                ]);
            }

            foreach ([
                'INV' => 'INV', 'SINV' => 'SINV', 'JV' => 'JV', 'SO' => 'SO', 'PO' => 'PO',
                'CN' => 'CN', 'DN' => 'DN', 'RCP' => 'RCP', 'PAY' => 'PAY',
                'CP' => 'CP', 'CR' => 'CR',
            ] as $type => $prefix) {
                $existing = DB::table('AtlasFinanceDocumentNumber')->where('accountBookId', $company->id)
                    ->where('branchKey', 'DEFAULT')->where('documentType', $type)->first(['id']);
                if ($existing === null) {
                    DB::table('AtlasFinanceDocumentNumber')->insert([
                        'id' => (string) Str::uuid(), 'accountBookId' => $company->id, 'branchId' => null,
                        'branchKey' => 'DEFAULT', 'documentType' => $type, 'prefix' => $prefix, 'suffix' => '',
                        'nextNumber' => 1, 'numberWidth' => $type === 'JV' ? 4 : 5, 'includeYear' => false,
                        'editableOnEntry' => false, 'createdAt' => $now, 'updatedAt' => $now,
                    ]);
                }
            }
        });

        $this->command?->info('Local Atlas chart of accounts, fiscal year, and document sequences are ready.');
    }
}
