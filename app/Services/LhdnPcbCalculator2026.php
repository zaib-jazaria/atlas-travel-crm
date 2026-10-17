<?php

namespace App\Services;

use InvalidArgumentException;

/** LHDN 2026 computerized MTD formula for normal and additional remuneration. */
final class LhdnPcbCalculator2026
{
    private const TAX_BANDS = [
        [500000, 0, 0, 0], [2000000, 100, 500000, 0], [3500000, 300, 2000000, 15000],
        [5000000, 600, 3500000, 60000], [7000000, 1100, 5000000, 150000],
        [10000000, 1900, 7000000, 370000], [40000000, 2500, 10000000, 940000],
        [60000000, 2600, 40000000, 8440000], [200000000, 2800, 60000000, 13640000],
        [PHP_INT_MAX, 3000, 200000000, 52840000],
    ];

    /**
     * @param array{residency: string, taxCategory: int, month: int, priorNetRemuneration: string,
     * priorEpf: string, normalRemuneration: string, normalEpf: string, projectedMonthlyNormal: string,
     * additionalRemuneration?: string, additionalEpf?: string,
     * disabledSelfRelief?: string, disabledSpouseRelief?: string, qualifyingChildRelief?: string,
     * priorOptionalReliefs?: string, currentOptionalReliefs?: string, priorPcb?: string,
     * priorZakat?: string, currentZakat?: string} $input
     * @return array{pcb: string, normalPcb: string, additionalPcb: string, annualChargeableIncome: string, method: string}
     */
    public function calculate(array $input): array
    {
        $month = (int) ($input['month'] ?? 0);
        $category = (int) ($input['taxCategory'] ?? 0);
        if ($month < 1 || $month > 12 || ! in_array($category, [1, 2, 3], true)) {
            throw new InvalidArgumentException('PCB month and LHDN tax category must be supplied.');
        }

        if (($input['residency'] ?? 'RESIDENT') === 'NON_RESIDENT') {
            $taxableMonthly = $this->toCents($input['normalRemuneration']);
            $taxableAdditional = $this->toCents($input['additionalRemuneration'] ?? '0.00');
            $monthly = $this->floorRatio(($taxableMonthly + $taxableAdditional) * 30, 100);

            return ['pcb' => $this->money($monthly), 'normalPcb' => $this->money($this->floorRatio($taxableMonthly * 30, 100)),
                'additionalPcb' => $this->money($this->floorRatio($taxableAdditional * 30, 100)),
                'annualChargeableIncome' => $this->money(($taxableMonthly + $taxableAdditional) * 12), 'method' => 'LHDN-PCB-2026-NON-RESIDENT-30-PERCENT'];
        }

        if (($input['residency'] ?? '') !== 'RESIDENT') {
            throw new InvalidArgumentException('Residency must be RESIDENT or NON_RESIDENT and supported by the employee tax record.');
        }

        $remainingMonths = 12 - $month;
        $priorEpf = $this->toCents($input['priorEpf']);
        $currentEpf = $this->toCents($input['normalEpf']);
        $annualEpfReliefCap = 400000;
        $futureEpfRoom = max(0, $annualEpfReliefCap - $priorEpf - $currentEpf);
        $futureEpfPerMonth = $remainingMonths > 0 ? min($currentEpf, intdiv($futureEpfRoom, $remainingMonths)) : 0;
        $futureNormalNet = max(0, $this->toCents($input['projectedMonthlyNormal']) - $futureEpfPerMonth);
        $currentNormalNet = max(0, $this->toCents($input['normalRemuneration']) - min($currentEpf, max(0, $annualEpfReliefCap - $priorEpf)));
        $additional = $this->toCents($input['additionalRemuneration'] ?? '0.00');
        $additionalEpf = min($this->toCents($input['additionalEpf'] ?? '0.00'), max(0, $annualEpfReliefCap - $priorEpf - $currentEpf));
        $reliefs = 900000 + ($category === 2 ? 400000 : 0)
            + $this->toCents($input['disabledSelfRelief'] ?? '0.00')
            + $this->toCents($input['disabledSpouseRelief'] ?? '0.00')
            + $this->toCents($input['qualifyingChildRelief'] ?? '0.00')
            + $this->toCents($input['priorOptionalReliefs'] ?? '0.00')
            + $this->toCents($input['currentOptionalReliefs'] ?? '0.00');
        $priorNet = $this->toCents($input['priorNetRemuneration']);
        $chargeableBeforeAdditional = max(0, $priorNet + $currentNormalNet + ($futureNormalNet * $remainingMonths) - $reliefs);
        $chargeableWithAdditional = max(0, $chargeableBeforeAdditional + max(0, $additional - $additionalEpf));
        $priorPcb = $this->toCents($input['priorPcb'] ?? '0.00');
        $priorZakat = $this->toCents($input['priorZakat'] ?? '0.00');
        $currentZakat = $this->toCents($input['currentZakat'] ?? '0.00');
        $monthsIncludingCurrent = $remainingMonths + 1;

        $annualTaxBeforeAdditional = $this->annualTax($chargeableBeforeAdditional, $category);
        $normalGrossPcb = max(0, intdiv(max(0, $annualTaxBeforeAdditional - $priorZakat - $priorPcb), $monthsIncludingCurrent));
        $normalNetPcb = max(0, $normalGrossPcb - $currentZakat);
        $annualPcbAtNormalRate = $priorPcb + ($normalGrossPcb * $monthsIncludingCurrent);
        $annualTaxWithAdditional = $this->annualTax($chargeableWithAdditional, $category);
        $additionalPcb = max(0, $annualTaxWithAdditional - $annualPcbAtNormalRate + $priorZakat + $currentZakat);
        $total = $normalNetPcb + $additionalPcb;

        return [
            'pcb' => $this->money($total), 'normalPcb' => $this->money($normalNetPcb),
            'additionalPcb' => $this->money($additionalPcb), 'annualChargeableIncome' => $this->money($chargeableWithAdditional),
            'method' => 'LHDN-PCB-COMPUTERIZED-SPEC-2026',
        ];
    }

    private function annualTax(int $chargeableIncome, int $taxCategory): int
    {
        $chargeableIncome = max(0, $chargeableIncome);
        foreach (self::TAX_BANDS as [$upperBound, $rateBasisPoints, $lowerBound, $baseTax]) {
            if ($chargeableIncome <= $upperBound) {
                $tax = $baseTax + $this->floorRatio(max(0, $chargeableIncome - $lowerBound) * $rateBasisPoints, 10000);
                $rebate = $chargeableIncome <= 3500000 ? ($taxCategory === 2 ? 80000 : 40000) : 0;

                return max(0, $tax - $rebate);
            }
        }

        return 0;
    }

    private function toCents(string $amount): int
    {
        if (! preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $amount)) {
            throw new InvalidArgumentException('PCB inputs must be non-negative amounts with up to two decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function floorRatio(int $amount, int $denominator): int
    {
        return intdiv($amount, $denominator);
    }

    private function money(int $amount): string
    {
        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
