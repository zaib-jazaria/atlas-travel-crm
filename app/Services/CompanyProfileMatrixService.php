<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CompanyProfileMatrixService
{
    /** @param list<string> $enabledCurrencies @param list<string> $branchIds */
    public function validateForCompany(string $accountBookId, string $baseCurrency, array $enabledCurrencies, array $branchIds): array
    {
        $currencies = array_values(array_unique(array_map('strtoupper', $enabledCurrencies)));
        if (! preg_match('/^[A-Z]{3}$/', strtoupper($baseCurrency)) || $currencies === [] || ! in_array(strtoupper($baseCurrency), $currencies, true)) {
            throw ValidationException::withMessages(['currencies' => 'Choose valid ISO 4217 currencies and include the company base currency.']);
        }

        foreach ($currencies as $currency) {
            if (! preg_match('/^[A-Z]{3}$/', $currency)) {
                throw ValidationException::withMessages(['currencies' => 'Currency codes must use three uppercase ISO 4217 letters.']);
            }
        }
        $branchIds = array_values(array_unique($branchIds));
        if ($branchIds !== []) {
            $activeBranches = DB::table('AtlasBranch')->where('accountBookId', $accountBookId)->where('active', true)->whereIn('id', $branchIds)->count();
            if ($activeBranches !== count($branchIds)) {
                throw ValidationException::withMessages(['branches' => 'Every branch allocation must refer to an active branch in this company.']);
            }
        }

        return ['baseCurrency' => strtoupper($baseCurrency), 'enabledCurrencies' => $currencies, 'branchIds' => $branchIds];
    }

    /** @param list<string> $enabledCurrencies @param list<string> $branchIds @param array<string, string|null> $taxRegistry */
    public function save(string $accountBookId, string $baseCurrency, array $enabledCurrencies, array $branchIds, array $taxRegistry, string $userId): void
    {
        $matrix = $this->validateForCompany($accountBookId, $baseCurrency, $enabledCurrencies, $branchIds);
        DB::transaction(function () use ($accountBookId, $matrix, $taxRegistry, $userId): void {
            DB::table('AccountBook')->where('id', $accountBookId)->update(['baseCurrency' => $matrix['baseCurrency'], 'updatedAt' => now()]);
            $settings = DB::table('AtlasCompanySettings')->where('accountBookId', $accountBookId)->first();
            $values = ['baseCurrency' => $matrix['baseCurrency'], 'enabledCurrencies' => json_encode($matrix['enabledCurrencies'], JSON_THROW_ON_ERROR),
                'branchIds' => json_encode($matrix['branchIds'], JSON_THROW_ON_ERROR), 'updatedById' => $userId, 'updatedAt' => now()];
            if ($settings) {
                DB::table('AtlasCompanySettings')->where('id', $settings->id)->update($values);
            } else {
                DB::table('AtlasCompanySettings')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $accountBookId, ...$values, 'createdAt' => now()]);
            }
            $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $accountBookId)->first();
            if (! $profile) {
                throw ValidationException::withMessages(['company' => 'Create the company profile before saving tax registry settings.']);
            }
            DB::table('TravelCompanyProfile')->where('accountBookId', $accountBookId)->update([...$taxRegistry, 'updatedAt' => now()]);
        });
    }
}
