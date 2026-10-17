<?php

namespace App\Services;

use InvalidArgumentException;

/** Builds an annual Form EA data set from reviewed monthly payroll ledger rows. */
final class FormEaAggregationService
{
    private const AMOUNT_FIELDS = [
        'basicSalary', 'allowances', 'commission', 'bonus', 'overtime', 'benefitsInKind',
        'livingAccommodation', 'gratuity', 'taxBorneByEmployer', 'taxExemptRemuneration',
        'employeeEpf', 'employeeSocso', 'employeeEis', 'pcb', 'cp38',
    ];

    /**
     * @param  list<array{month: int, approved: bool, amounts: array<string, int|string>}>  $ledgerRows
     * @return array{taxYear: int, periodsIncluded: int, totals: array<string, string>}
     */
    public function aggregate(int $taxYear, array $ledgerRows, ?array $expectedMonths = null): array
    {
        $expectedMonths ??= range(1, 12);
        $expectedMonths = array_values(array_unique(array_map('intval', $expectedMonths)));
        if (array_diff($expectedMonths, range(1, 12)) !== []) {
            throw new InvalidArgumentException('Expected payroll months must be within the tax year.');
        }
        $byMonth = [];
        foreach ($ledgerRows as $row) {
            $month = (int) ($row['month'] ?? 0);
            if ($month < 1 || $month > 12 || isset($byMonth[$month])) {
                throw new InvalidArgumentException('Annual payroll must have at most one ledger row per month.');
            }
            if (($row['approved'] ?? false) !== true) {
                throw new InvalidArgumentException('Form EA can only include approved payroll periods.');
            }
            $byMonth[$month] = $row;
        }
        if (array_diff($expectedMonths, array_keys($byMonth)) !== [] || array_diff(array_keys($byMonth), $expectedMonths) !== []) {
            throw new InvalidArgumentException('Form EA requires an approved payroll ledger row for every expected month of employment.');
        }

        $totalsCents = array_fill_keys(self::AMOUNT_FIELDS, 0);
        foreach ($byMonth as $row) {
            foreach (self::AMOUNT_FIELDS as $field) {
                $totalsCents[$field] += $this->toCents($row['amounts'][$field] ?? 0);
            }
        }

        return [
            'taxYear' => $taxYear,
            'periodsIncluded' => count($byMonth),
            'totals' => array_map(fn (int $cents): string => $this->fromCents($cents), $totalsCents),
        ];
    }

    private function toCents(int|string $amount): int
    {
        $normalized = trim((string) $amount);
        if (! preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $normalized)) {
            throw new InvalidArgumentException('Payroll amounts must be non-negative and have no more than two decimal places.');
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function fromCents(int $amount): string
    {
        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
