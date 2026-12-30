<?php

namespace Database\Seeders;

use App\Services\LhdnPcbCalculator2026;
use App\Services\MalaysiaStatutoryDeductionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Creates clearly marked, repeatable local HR demo records for January–October 2026.
 * Payroll periods remain drafts and annual statutory filings remain preparing.
 */
final class AtlasHrDemoDataSeeder extends Seeder
{
    private const YEAR = 2026;

    /** @var list<array{employeeNo: string, name: string, department: string, title: string, salary: int, allowance: int, birthDate: string, commission: bool}> */
    private const PEOPLE = [
        ['employeeNo' => 'DEMO26-001', 'name' => 'Aina Sofea', 'department' => 'Operations', 'title' => 'Tour Operations Executive', 'salary' => 4200, 'allowance' => 350, 'birthDate' => '1992-04-18', 'commission' => false],
        ['employeeNo' => 'DEMO26-002', 'name' => 'Daniel Wong', 'department' => 'Sales', 'title' => 'Travel Consultant', 'salary' => 3800, 'allowance' => 300, 'birthDate' => '1995-09-07', 'commission' => true],
        ['employeeNo' => 'DEMO26-003', 'name' => 'Kavitha Raj', 'department' => 'Finance', 'title' => 'Finance Executive', 'salary' => 5100, 'allowance' => 450, 'birthDate' => '1988-02-22', 'commission' => false],
        ['employeeNo' => 'DEMO26-004', 'name' => 'Amirul Hadi', 'department' => 'Sales', 'title' => 'Senior Travel Consultant', 'salary' => 5600, 'allowance' => 500, 'birthDate' => '1986-11-03', 'commission' => true],
        ['employeeNo' => 'DEMO26-005', 'name' => 'Mei Lin Tan', 'department' => 'Administration', 'title' => 'Office Administrator', 'salary' => 3300, 'allowance' => 250, 'birthDate' => '1998-06-14', 'commission' => false],
        ['employeeNo' => 'DEMO26-006', 'name' => 'Farah Nabilah', 'department' => 'Marketing', 'title' => 'Marketing Executive', 'salary' => 4400, 'allowance' => 400, 'birthDate' => '1993-01-27', 'commission' => false],
        ['employeeNo' => 'DEMO26-007', 'name' => 'Hafiz Rahman', 'department' => 'Operations', 'title' => 'Transport Coordinator', 'salary' => 3500, 'allowance' => 300, 'birthDate' => '1996-12-09', 'commission' => false],
        ['employeeNo' => 'DEMO26-008', 'name' => 'Siti Aisyah', 'department' => 'Sales', 'title' => 'Travel Consultant', 'salary' => 4000, 'allowance' => 325, 'birthDate' => '1994-07-31', 'commission' => true],
    ];

    public function run(): void
    {
        if (! app()->environment('local', 'testing', 'Development')) {
            throw new \RuntimeException('Atlas HR demo data may only be seeded in local or testing environments.');
        }

        $owner = DB::table('User')->whereIn('accountBookId', DB::table('AccountBook')->where('code', AtlasLocalCompanySeeder::COMPANY_CODE)->select('id'))->whereRaw('LOWER("email") = ?', ['ariff@jazaria.ai'])->first(['id', 'accountBookId']);
        $company = DB::table('AccountBook')->where('code', 'ATLASLOCAL')->first(['id']);
        $company ??= $owner?->accountBookId ? DB::table('AccountBook')->where('id', $owner->accountBookId)->first(['id']) : null;
        $branch = $company ? DB::table('AtlasBranch')->where('accountBookId', $company->id)->where('code', 'HQ')->first(['id']) : null;
        if (! $company || ! $owner) {
            throw new \RuntimeException('Seed the local company and admin user before seeding Atlas HR demo data.');
        }

        DB::transaction(function () use ($company, $owner, $branch): void {
            $employees = $this->seedEmployees($company->id, $branch?->id, $owner->id);
            $this->seedAttendance($company->id, $employees);
            $this->seedLeaveAndClaims($company->id, $employees, $owner->id);
            $this->seedPayroll($company->id, $employees, $owner->id);
            $this->seedStatutoryFilings($company->id, $owner->id);
        }, 3);

        $this->command?->info('Seeded 8 fictional HR demo employees and January–October 2026 payroll, overtime, attendance, leave, claims, and draft statutory records.');
    }

    /** @return list<array<string, mixed>> */
    private function seedEmployees(string $companyId, ?string $branchId, string $managerId): array
    {
        $now = now();
        $employees = [];
        foreach (self::PEOPLE as $index => $person) {
            $existing = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('employeeNo', $person['employeeNo'])->first(['id']);
            // Scope deterministic ids by company so a second local tenant can seed the
            // same sample employee numbers without colliding on the global primary key.
            $id = $existing?->id ?? $this->demoUuid($companyId.':employee:'.$person['employeeNo']);
            $values = [
                'accountBookId' => $companyId, 'branchId' => $branchId, 'userId' => null,
                'employeeNo' => $person['employeeNo'], 'fullName' => '[DEMO] '.$person['name'],
                'employmentStatus' => 'ACTIVE', 'startDate' => '2026-01-01', 'endDate' => null,
                'department' => $person['department'], 'jobTitle' => $person['title'], 'managerUserId' => $managerId,
                'basicSalary' => $this->money($person['salary']), 'fixedAllowance' => $this->money($person['allowance']),
                // Deliberately omit real-looking identity, tax and statutory identifiers in demo records.
                'identityNumber' => null, 'taxNumber' => null, 'epfNumber' => 'DEMO-EPF-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'socsoNumber' => 'DEMO-SOCSO-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'eisNumber' => 'DEMO-EIS-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'countryCode' => 'MY', 'citizenship' => 'MY', 'dateOfBirth' => $person['birthDate'],
                'oldIdentityNumber' => null, 'passportNumber' => null, 'updatedAt' => $now,
            ];
            if ($existing) {
                DB::table('AtlasEmployee')->where('id', $id)->update($values);
            } else {
                DB::table('AtlasEmployee')->insert(['id' => $id, ...$values, 'createdAt' => $now]);
            }
            $employees[] = [...$person, 'id' => $id, 'fullName' => '[DEMO] '.$person['name']];
        }

        return $employees;
    }

    /** @param list<array<string, mixed>> $employees */
    private function seedAttendance(string $companyId, array $employees): void
    {
        $rows = [];
        foreach ($employees as $index => $employee) {
            for ($month = 1; $month <= 10; $month++) {
                $start = CarbonImmutable::create(self::YEAR, $month, 1, 9, 0, 0, 'Asia/Kuala_Lumpur');
                $lastDay = $month === 10 ? 21 : $start->endOfMonth()->day;
                $overtimeLeft = ($index * 3 + $month * 2) % 11;
                for ($day = 1; $day <= $lastDay; $day++) {
                    $date = $start->setDay($day);
                    if ($date->isWeekend() || ($day + $index) % 11 === 0) {
                        continue;
                    }
                    $dailyOvertimeHours = min(3, $overtimeLeft);
                    $overtimeLeft -= $dailyOvertimeHours;
                    $clockIn = $date->setTime(9, 0)->addMinutes(($day + $index) % 9);
                    $clockOut = $date->setTime(18, 0)->addHours($dailyOvertimeHours)->addMinutes(($day + 2 * $index) % 16);
                    $id = $this->demoUuid($companyId.':attendance:'.$employee['employeeNo'].':'.$date->toDateString());
                    $rows[] = [
                        'id' => $id, 'accountBookId' => $companyId, 'employeeId' => $employee['id'],
                        'clockIn' => $clockIn, 'clockOut' => $clockOut, 'clockOutNote' => null, 'workedMinutes' => 480 + ($dailyOvertimeHours * 60),
                        'status' => 'APPROVED', 'shiftStart' => $date->setTime(9, 0), 'shiftEnd' => $date->setTime(18, 0),
                        'mode' => 'WORK', 'note' => 'DEMO SAMPLE ATTENDANCE'.($dailyOvertimeHours > 0 ? '; DEMO OT: '.$dailyOvertimeHours.' hours' : ''), 'createdAt' => $clockIn,
                    ];
                }
            }
        }
        $this->upsertChunks('AtlasHrAttendance', $rows);
    }

    /** @param list<array<string, mixed>> $employees */
    private function seedLeaveAndClaims(string $companyId, array $employees, string $ownerId): void
    {
        foreach ($employees as $index => $employee) {
            $leavePlans = [
                [2, 5 + ($index % 4), 'Annual'], [4, 12 + ($index % 5), 'Sick'],
                [7, 8 + ($index % 6), 'Annual'], [9, 17 + ($index % 5), 'Sick'],
            ];
            foreach ($leavePlans as $slot => [$month, $day, $type]) {
                $start = CarbonImmutable::create(self::YEAR, $month, $day, 0, 0, 0, 'Asia/Kuala_Lumpur');
                $end = $type === 'Annual' ? $start->addDay() : $start;
                $createdAt = $start->subDays(10)->setTime(10, 0);
                $cycle = ($index + $slot) % 7;
                $status = $cycle === 0 ? 'PENDING' : ($cycle === 1 ? 'REJECTED' : 'APPROVED');
                if ($index === 0 && $slot === 3) {
                    $start = CarbonImmutable::create(2026, 10, 20, 0, 0, 0, 'Asia/Kuala_Lumpur');
                    $end = $start->addDays(2);
                    $createdAt = $start->subDays(10)->setTime(10, 0);
                    $status = 'APPROVED';
                }
                [$step, $trail, $reviewedBy, $reviewedAt] = $this->reviewState($status, $createdAt, $ownerId);
                $id = $this->demoUuid($companyId.':leave:'.$employee['employeeNo'].':'.$month.':'.$slot);
                DB::table('AtlasHrLeaveRequest')->upsert([[
                    'id' => $id, 'accountBookId' => $companyId, 'employeeId' => $employee['id'], 'leaveType' => $type,
                    'startDate' => $start->toDateString(), 'endDate' => $end->toDateString(),
                    'reason' => 'DEMO SAMPLE '.$type.' LEAVE', 'attachmentName' => null, 'attachmentMime' => null, 'attachmentData' => null,
                    'status' => $status, 'approvalStep' => $step, 'reviewTrail' => $trail, 'reviewedById' => $reviewedBy,
                    'reviewedAt' => $reviewedAt, 'createdAt' => $createdAt, 'updatedAt' => $reviewedAt ?? $createdAt,
                ]], ['id'], ['leaveType', 'startDate', 'endDate', 'reason', 'status', 'approvalStep', 'reviewTrail', 'reviewedById', 'reviewedAt', 'updatedAt']);
            }

            for ($month = 1; $month <= 10; $month++) {
                for ($claimNo = 1; $claimNo <= 2; $claimNo++) {
                    $serial = (($month - 1) * count($employees) * 2) + ($index * 2) + $claimNo;
                    $claimDate = CarbonImmutable::create(self::YEAR, $month, $claimNo === 1 ? 6 + ($index % 5) : 17 + ($index % 6), 0, 0, 0, 'Asia/Kuala_Lumpur');
                    $createdAt = $claimDate->setTime(16, 0);
                    $status = $serial % 11 === 0 ? 'PENDING' : ($serial % 13 === 0 ? 'REJECTED' : 'APPROVED');
                    [$step, $trail, $reviewedBy, $reviewedAt] = $this->reviewState($status, $createdAt, $ownerId);
                    $reference = 'DEMO-CLAIM-2026-'.str_pad((string) $serial, 4, '0', STR_PAD_LEFT);
                    $amount = 28 + (($serial * 17) % 175) + (($serial % 4) / 4);
                    $amount = round($amount, 2);
                    $id = $this->demoUuid($companyId.':claim:'.$employee['employeeNo'].':'.$month.':'.$claimNo);
                    DB::table('AtlasHrClaim')->upsert([[
                        'id' => $id, 'accountBookId' => $companyId, 'employeeId' => $employee['id'],
                        'claimDate' => $claimDate->toDateString(), 'category' => 'Travel',
                        'description' => 'DEMO SAMPLE: local travel expense '.$claimNo.' for '.$claimDate->format('F Y'),
                        'amount' => $this->money($amount), 'receiptRef' => $reference,
                        'attachmentName' => $reference.'.pdf', 'attachmentMime' => 'application/pdf',
                        'attachmentData' => $this->demoReceiptPdf($reference, $employee['fullName'], $amount, $claimDate->toDateString()),
                        'customValues' => json_encode(['demo' => true], JSON_THROW_ON_ERROR), 'distanceKm' => null,
                        'status' => $status, 'approvalStep' => $step, 'reviewTrail' => $trail,
                        'reviewedById' => $reviewedBy, 'reviewedAt' => $reviewedAt,
                        'createdAt' => $createdAt, 'updatedAt' => $reviewedAt ?? $createdAt,
                    ]], ['id'], ['claimDate', 'category', 'description', 'amount', 'receiptRef', 'attachmentName', 'attachmentMime', 'attachmentData', 'customValues', 'distanceKm', 'status', 'approvalStep', 'reviewTrail', 'reviewedById', 'reviewedAt', 'updatedAt']);
                }
            }
        }
    }

    /** @param list<array<string, mixed>> $employees */
    private function seedPayroll(string $companyId, array $employees, string $ownerId): void
    {
        $statutory = new MalaysiaStatutoryDeductionService;
        $pcbCalculator = new LhdnPcbCalculator2026;
        foreach ($employees as $employee) {
            $priorGross = 0.0;
            $priorEpf = 0.0;
            for ($month = 1; $month <= 10; $month++) {
                $now = now();
                $run = DB::table('AtlasPayrollRun')->where('accountBookId', $companyId)->where('year', self::YEAR)->where('month', $month)->first(['id']);
                $runId = $run?->id ?? $this->demoUuid('payroll-run:'.$companyId.':'.self::YEAR.':'.$month);
                $runValues = ['accountBookId' => $companyId, 'year' => self::YEAR, 'month' => $month, 'status' => 'DRAFT', 'approvedById' => null, 'approvedAt' => null, 'updatedAt' => $now];
                if ($run) {
                    DB::table('AtlasPayrollRun')->where('id', $runId)->update($runValues);
                } else {
                    DB::table('AtlasPayrollRun')->insert(['id' => $runId, ...$runValues, 'createdById' => $ownerId, 'createdAt' => $now]);
                }

                $index = array_search($employee['employeeNo'], array_column(self::PEOPLE, 'employeeNo'), true);
                $overtimeHours = ($index * 3 + $month * 2) % 11;
                $hourlyRate = ($employee['salary'] + $employee['allowance']) / 26 / 8;
                $overtime = round($hourlyRate * 1.5 * $overtimeHours, 2);
                $commission = $employee['commission'] ? (80 + (($index * 35 + $month * 19) % 260)) : 0;
                $bonus = in_array($month, [3, 6, 9], true) ? 250 + ($index * 25) : 0;
                $benefits = $index === 5 ? 100 : 0;
                $regular = $employee['salary'] + $employee['allowance'];
                $epfWages = $regular + $commission + $bonus;
                $gross = $epfWages + $overtime + $benefits;
                $age = CarbonImmutable::parse($employee['birthDate'])->diffInYears(CarbonImmutable::create(self::YEAR, $month, 1)->endOfMonth());
                $eligibility = ['age' => $age, 'citizenship' => 'MY', 'socsoEligible' => true, 'socsoCategory' => 'FIRST', 'eisEligible' => true];
                $statutoryAmounts = $statutory->calculate($this->money($epfWages), $eligibility, self::YEAR, $month, $this->money($gross), $this->money($gross));
                $normalStatutory = $statutory->calculate($this->money($regular), $eligibility, self::YEAR, $month, $this->money($regular), $this->money($regular));
                $pcb = $pcbCalculator->calculate([
                    'residency' => 'RESIDENT', 'taxCategory' => 1, 'month' => $month,
                    'priorNetRemuneration' => $this->money(max(0, $priorGross - $priorEpf)), 'priorEpf' => $this->money($priorEpf),
                    'normalRemuneration' => $this->money($regular), 'normalEpf' => $normalStatutory['epfEmployee'],
                    'projectedMonthlyNormal' => $this->money($regular),
                    'additionalRemuneration' => $this->money($overtime + $commission + $bonus + $benefits),
                    'additionalEpf' => $this->money(max(0, (float) $statutoryAmounts['epfEmployee'] - (float) $normalStatutory['epfEmployee'])),
                ]);

                $line = [
                    'grossWages' => $this->money($gross), 'epfEmployee' => $statutoryAmounts['epfEmployee'], 'epfEmployer' => $statutoryAmounts['epfEmployer'],
                    'socsoEmployee' => $statutoryAmounts['socsoEmployee'], 'socsoEmployer' => $statutoryAmounts['socsoEmployer'],
                    'eisEmployee' => $statutoryAmounts['eisEmployee'], 'eisEmployer' => $statutoryAmounts['eisEmployer'],
                    'pcb' => $pcb['pcb'], 'cp38' => '0.00', 'skbbkEmployee' => '0.00', 'source' => 'DEMO_SEEDED', 'updatedAt' => $now,
                ];
                $existingLine = DB::table('AtlasPayrollLine')->where('payrollRunId', $runId)->where('employeeId', $employee['id'])->first(['id']);
                if ($existingLine) {
                    DB::table('AtlasPayrollLine')->where('id', $existingLine->id)->update($line);
                } else {
                    DB::table('AtlasPayrollLine')->insert(['id' => $this->demoUuid($companyId.':payroll-line:'.$employee['employeeNo'].':'.self::YEAR.':'.$month), 'payrollRunId' => $runId, 'employeeId' => $employee['id'], ...$line, 'createdAt' => $now]);
                }

                $remuneration = [
                    'accountBookId' => $companyId, 'payrollRunId' => $runId, 'employeeId' => $employee['id'],
                    'basicSalary' => $this->money($employee['salary']), 'allowances' => $this->money($employee['allowance']),
                    'commission' => $this->money($commission), 'bonus' => $this->money($bonus), 'overtime' => $this->money($overtime),
                    'benefitsInKind' => $this->money($benefits), 'livingAccommodation' => '0.00', 'gratuity' => '0.00',
                    'taxBorneByEmployer' => '0.00', 'taxExemptRemuneration' => '0.00',
                    'employeeEpf' => $statutoryAmounts['epfEmployee'], 'employeeSocso' => $statutoryAmounts['socsoEmployee'],
                    'employeeEis' => $statutoryAmounts['eisEmployee'], 'pcb' => $pcb['pcb'], 'cp38' => '0.00',
                    'reviewedById' => $ownerId, 'reviewedAt' => $now, 'updatedAt' => $now,
                ];
                DB::table('AtlasPayrollRemuneration')->upsert([[
                    'id' => $this->demoUuid($companyId.':payroll-remuneration:'.$employee['employeeNo'].':'.self::YEAR.':'.$month),
                    ...$remuneration, 'createdAt' => $now,
                ]], ['payrollRunId', 'employeeId'], array_values(array_diff(array_keys($remuneration), ['payrollRunId', 'employeeId'])));

                $priorGross += $gross;
                $priorEpf += (float) $statutoryAmounts['epfEmployee'];
            }
        }
    }

    private function seedStatutoryFilings(string $companyId, string $ownerId): void
    {
        $now = now();
        foreach (['FORM_E', 'CP8D'] as $formType) {
            DB::table('AtlasStatutoryFiling')->upsert([[
                'id' => $this->demoUuid('statutory-filing:'.$companyId.':'.self::YEAR.':'.$formType),
                'accountBookId' => $companyId, 'year' => self::YEAR, 'formType' => $formType,
                'status' => 'PREPARING', 'filedAt' => null, 'receiptReference' => null,
                'updatedById' => $ownerId, 'createdAt' => $now, 'updatedAt' => $now,
            ]], ['accountBookId', 'year', 'formType'], ['status', 'filedAt', 'receiptReference', 'updatedById', 'updatedAt']);
        }
    }

    /** @return array{0: int, 1: ?string, 2: ?string, 3: ?CarbonImmutable} */
    private function reviewState(string $status, CarbonImmutable $createdAt, string $reviewerId): array
    {
        if ($status === 'PENDING') {
            return [0, null, null, null];
        }
        $steps = $status === 'APPROVED' ? ['APPROVED', 'APPROVED'] : ['REJECTED'];
        $trail = [];
        $reviewedAt = null;
        foreach ($steps as $index => $decision) {
            $reviewedAt = $createdAt->addHours(4 + ($index * 20));
            $trail[] = ['by' => $reviewerId, 'status' => $decision, 'at' => $reviewedAt->toIso8601String(), 'step' => $index + 1];
        }

        return [count($steps), json_encode($trail, JSON_THROW_ON_ERROR), $reviewerId, $reviewedAt];
    }

    /** @param list<array<string, mixed>> $rows */
    private function upsertChunks(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table($table)->upsert($chunk, ['id'], array_values(array_diff(array_keys($chunk[0]), ['id', 'createdAt'])));
        }
    }

    private function demoUuid(string $key): string
    {
        $hex = substr(hash('sha256', 'atlas-hr-demo:'.$key), 0, 32);
        $hex[12] = '5';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    private function money(float|int $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function demoReceiptPdf(string $reference, string $employee, float $amount, string $date): string
    {
        $lines = ['DEMO RECEIPT - NOT A TAX INVOICE', 'Atlas HR sample claim', 'Reference: '.$reference, 'Employee: '.$employee, 'Date: '.$date, 'Amount: MYR '.$this->money($amount), 'For software demonstration only.'];
        $commands = "BT\n/F1 12 Tf\n50 760 Td\n";
        foreach ($lines as $index => $line) {
            $line = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], preg_replace('/[^\x20-\x7E]/', ' ', $line) ?? $line);
            $commands .= ($index === 0 ? '' : "0 -20 Td\n").'('.$line.") Tj\n";
        }
        $commands .= "ET\n";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($commands)." >>\nstream\n".$commands.'endstream',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".$xrefOffset."\n%%EOF\n";
    }
}
