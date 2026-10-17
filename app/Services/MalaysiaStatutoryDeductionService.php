<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Versioned, decimal-safe statutory estimates. Production payroll must retain
 * the selected official schedule/version and employee eligibility facts.
 */
final class MalaysiaStatutoryDeductionService
{
    /** @param array{age: int, citizenship: string, permanentResident?: bool, epfMemberSince?: string|null, socsoCategory?: string, socsoEligible?: bool, eisEligible?: bool} $employee
     * @return array{epfEmployee: string, epfEmployer: string, socsoEmployee: string, socsoEmployer: string, eisEmployee: string, eisEmployer: string, schedule: string}
     */
    public function calculate(string $monthlyEpfWages, array $employee, int $year, int $month, ?string $monthlySocsoWages = null, ?string $monthlyEisWages = null): array
    {
        $epfWageCents = $this->toCents($monthlyEpfWages);
        $socsoWageCents = $this->toCents($monthlySocsoWages ?? $monthlyEpfWages);
        $eisWageCents = $this->toCents($monthlyEisWages ?? $monthlyEpfWages);
        $age = (int) ($employee['age'] ?? 0);
        if ($age < 14 || $age > 100) {
            throw new InvalidArgumentException('Employee age is required to determine statutory eligibility.');
        }

        $isMalaysian = in_array(strtoupper((string) ($employee['citizenship'] ?? 'MY')), ['MY', 'MYS', 'MALAYSIAN'], true);
        $isPermanentResident = (bool) ($employee['permanentResident'] ?? false);
        $memberSince = (string) ($employee['epfMemberSince'] ?? '2025-10-01');
        $legacyNonMalaysianMember = ! $isMalaysian && ! $isPermanentResident && $memberSince < '1998-08-01';
        $newNonMalaysianMember = ! $isMalaysian && ! $isPermanentResident && ! $legacyNonMalaysianMember;
        if ($newNonMalaysianMember) {
            // Third Schedule Part F, effective October 2025: 2% each, direct calculation.
            $epfEmployee = $this->epfPercentageContribution($epfWageCents, 2);
            $epfEmployer = $this->epfPercentageContribution($epfWageCents, 2);
        } elseif ($age >= 60 && $isMalaysian) {
            // Third Schedule Part E: Malaysian citizen aged 60+.
            $epfEmployee = 0;
            $epfEmployer = $this->epfScheduleContribution($epfWageCents, 4);
        } else {
            // Parts A/C: normal wage-range table up to RM20,000; percentage method above.
            $reducedSeniorRates = $age >= 60 && ($isPermanentResident || $legacyNonMalaysianMember);
            $employeeRate = $reducedSeniorRates ? 5.5 : 11;
            $employerRate = $reducedSeniorRates
                ? ($epfWageCents <= 500000 ? 6.5 : 6)
                : ($epfWageCents <= 500000 ? 13 : 12);
            $epfEmployee = $this->epfScheduleContribution($epfWageCents, $employeeRate);
            $epfEmployer = $this->epfScheduleContribution($epfWageCents, $employerRate);
        }

        $socsoEligible = (bool) ($employee['socsoEligible'] ?? false);
        $eisEligible = (bool) ($employee['eisEligible'] ?? false);
        $socsoCategory = $employee['socsoCategory'] ?? 'FIRST';
        if (! in_array($socsoCategory, ['FIRST', 'SECOND'], true)) {
            throw new InvalidArgumentException('Select the applicable PERKESO category from verified employee eligibility.');
        }
        if (! ($isMalaysian || $isPermanentResident) && $socsoEligible) {
            throw new InvalidArgumentException('Foreign-worker PERKESO schedules require the correct effective-date phase and cannot use the Malaysian employee rate table.');
        }
        $assumedSocsoWage = $this->perkesoAssumedWage(min($socsoWageCents, 600000));
        $assumedEisWage = $this->perkesoAssumedWage(min($eisWageCents, 600000));
        $socsoEmployee = $socsoEligible && $socsoCategory === 'FIRST' ? $this->roundToFiveCents($this->roundCents($assumedSocsoWage * 50, 10000)) : 0;
        $socsoEmployerRate = $socsoCategory === 'SECOND' ? 125 : 175;
        $socsoEmployer = $socsoEligible ? $this->roundToFiveCents($this->roundCents($assumedSocsoWage * $socsoEmployerRate, 10000)) : 0;
        $eisEmployee = $eisEligible ? $this->roundToFiveCents($this->roundCents($assumedEisWage * 20, 10000)) : 0;
        $eisEmployer = $eisEligible ? $this->roundToFiveCents($this->roundCents($assumedEisWage * 20, 10000)) : 0;

        return [
            'epfEmployee' => $this->fromCents($epfEmployee), 'epfEmployer' => $this->fromCents($epfEmployer),
            'socsoEmployee' => $this->fromCents($socsoEmployee), 'socsoEmployer' => $this->fromCents($socsoEmployer),
            'eisEmployee' => $this->fromCents($eisEmployee), 'eisEmployer' => $this->fromCents($eisEmployer),
            'schedule' => sprintf('EPF-3RD-SCHEDULE-2025-10;SOCSO-CURRENT-2024-10;EIS-CURRENT-2024-10;period=%04d-%02d', $year, $month),
        ];
    }

    private function toCents(string $amount): int
    {
        if (! preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $amount)) {
            throw new InvalidArgumentException('Wages must be a non-negative MYR amount with at most two decimals.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    /** KWSP band approach: contributions use the upper RM20 wage band up to RM20,000. */
    private function epfScheduleContribution(int $wageCents, float $rate): int
    {
        if ($wageCents <= 1000) {
            return 0;
        }
        if ($wageCents > 2000000) {
            return $this->epfPercentageContribution($wageCents, $rate);
        }
        $upperBandCents = (int) (ceil($wageCents / 2000) * 2000);
        $rateTimesTen = (int) round($rate * 10);

        return intdiv(($upperBandCents * $rateTimesTen) + 99999, 100000) * 100;
    }

    /** Direct EPF percentage path is permitted for wages above RM20,000 and Part F. */
    private function epfPercentageContribution(int $wageCents, float $rate): int
    {
        $rateTimesTen = (int) round($rate * 10);

        return intdiv(($wageCents * $rateTimesTen) + 99999, 100000) * 100;
    }

    private function roundCents(int $product, int $denominator): int
    {
        return intdiv($product + intdiv($denominator, 2), $denominator);
    }

    private function roundToFiveCents(int $amount): int
    {
        return intdiv($amount + 2, 5) * 5;
    }

    private function perkesoAssumedWage(int $wageCents): int
    {
        $smallBands = [
            [3000, 2500], [5000, 4000], [7000, 6000], [10000, 8500], [14000, 12000],
            [20000, 17000], [30000, 25000], [40000, 35000], [50000, 45000],
        ];
        foreach ($smallBands as [$ceiling, $assumed]) {
            if ($wageCents <= $ceiling) {
                return $assumed;
            }
        }

        return min(595000, intdiv($wageCents - 1, 10000) * 10000 + 5000);
    }

    private function fromCents(int $amount): string
    {
        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
