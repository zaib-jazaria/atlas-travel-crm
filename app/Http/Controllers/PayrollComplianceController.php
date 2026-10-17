<?php

namespace App\Http\Controllers;

use App\Services\FormEaAggregationService;
use App\Services\LhdnPcbCalculator2026;
use App\Services\MalaysiaStatutoryDeductionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PayrollComplianceController extends Controller
{
    private const FIELDS = [
        'basicSalary', 'allowances', 'commission', 'bonus', 'overtime', 'benefitsInKind',
        'livingAccommodation', 'gratuity', 'taxBorneByEmployer', 'taxExemptRemuneration',
        'employeeEpf', 'employeeSocso', 'employeeEis', 'pcb', 'cp38',
    ];

    public function formEa(Request $request, int $year, FormEaAggregationService $service): JsonResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $this->authorizePayroll($request);
        $periods = DB::table('AtlasPayrollRun')->where('accountBookId', $companyId)->where('year', $year)->get(['id', 'month', 'status']);
        abort_unless($periods->count() === 12 && $periods->every(static fn (object $period): bool => $period->status === 'APPROVED'), 422,
            'Form EA requires 12 approved monthly payroll periods in the selected tax year.');
        $periodById = $periods->keyBy('id');
        $companyProfile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first([
            'name', 'tin', 'registrationNumber', 'lhdnEmployerNumber', 'legalAddress1', 'legalAddress2',
            'legalCity', 'legalState', 'legalPostCode', 'legalCountry', 'mailingAddress1', 'mailingAddress2',
            'mailingCity', 'mailingState', 'mailingPostCode', 'mailingCountry',
        ]);
        abort_unless($companyProfile && $companyProfile->name && ($companyProfile->tin || $companyProfile->registrationNumber)
            && $companyProfile->lhdnEmployerNumber && ($companyProfile->legalAddress1 || $companyProfile->mailingAddress1), 422,
            'Complete the employer identity, LHDN employer number, and address before preparing Form EA.');
        $employees = DB::table('AtlasEmployee as e')
            ->join('AtlasPayrollLine as line', 'line.employeeId', '=', 'e.id')
            ->join('AtlasPayrollRun as run', 'run.id', '=', 'line.payrollRunId')
            ->leftJoin('AtlasPayrollRemuneration as r', function ($join): void {
                $join->on('r.employeeId', '=', 'e.id')->on('r.payrollRunId', '=', 'run.id');
            })
            ->where('e.accountBookId', $companyId)->where('run.accountBookId', $companyId)->where('run.year', $year)
            ->select(['e.id', 'e.employeeNo', 'e.fullName', 'e.identityNumber', 'e.taxNumber', 'e.startDate', 'e.endDate', 'e.jobTitle', 'run.id as payrollRunId',
                ...array_map(static fn (string $field): string => 'r.'.$field.' as '.$field, self::FIELDS)])
            ->orderBy('e.fullName')->get()->groupBy('id');
        abort_if($employees->isEmpty(), 422, 'No payroll lines are available for Form EA.');

        $result = [];
        foreach ($employees as $employeeId => $ledger) {
            $rows = [];
            foreach ($ledger as $line) {
                $run = $periodById->get($line->payrollRunId);
                $amounts = [];
                foreach (self::FIELDS as $field) {
                    abort_if($line->{$field} === null, 422, $line->fullName.' is missing a reviewed remuneration breakdown for a payroll period.');
                    $amounts[$field] = (string) $line->{$field};
                }
                $rows[] = ['month' => (int) $run->month, 'approved' => true, 'amounts' => $amounts];
            }
            $employee = $ledger->first();
            $startMonth = $employee->startDate && Carbon::parse($employee->startDate)->year === $year ? Carbon::parse($employee->startDate)->month : 1;
            $endMonth = $employee->endDate && Carbon::parse($employee->endDate)->year === $year ? Carbon::parse($employee->endDate)->month : 12;
            abort_if($startMonth > $endMonth, 422, $employee->fullName.' has employment dates outside the selected tax year.');
            $totals = $service->aggregate($year, $rows, range($startMonth, $endMonth));
            abort_unless($employee->employeeNo && $employee->fullName && ($employee->identityNumber || $employee->taxNumber), 422,
                $employee->fullName.' needs an employee number, full name, and tax or identity number before Form EA can be prepared.');
            $remuneration = $totals['totals'];
            $taxableRemunerationCents = collect(['basicSalary', 'allowances', 'commission', 'bonus', 'overtime', 'benefitsInKind', 'livingAccommodation', 'gratuity', 'taxBorneByEmployer'])
                ->sum(fn (string $field): int => $this->cents($remuneration[$field]));
            $result[] = [
                'employee' => ['id' => $employeeId, 'employeeNo' => $employee->employeeNo, 'fullName' => $employee->fullName,
                    'identityNumber' => $employee->identityNumber, 'taxNumber' => $employee->taxNumber,
                    'jobTitle' => $employee->jobTitle, 'startDate' => $employee->startDate, 'endDate' => $employee->endDate],
                'taxYear' => $year,
                'periodsIncluded' => $totals['periodsIncluded'],
                'formEA' => [
                    'employer' => [
                        'name' => $companyProfile->name, 'tin' => $companyProfile->tin, 'registrationNumber' => $companyProfile->registrationNumber,
                        'employerNumber' => $companyProfile->lhdnEmployerNumber,
                        'addressLine1' => $companyProfile->legalAddress1 ?: $companyProfile->mailingAddress1,
                        'addressLine2' => $companyProfile->legalAddress2 ?: $companyProfile->mailingAddress2,
                        'city' => $companyProfile->legalCity ?: $companyProfile->mailingCity,
                        'state' => $companyProfile->legalState ?: $companyProfile->mailingState,
                        'postcode' => $companyProfile->legalPostCode ?: $companyProfile->mailingPostCode,
                        'country' => $companyProfile->legalCountry ?: $companyProfile->mailingCountry,
                    ],
                    'employee' => ['employeeNo' => $employee->employeeNo, 'fullName' => $employee->fullName, 'identityNumber' => $employee->identityNumber,
                        'taxNumber' => $employee->taxNumber, 'jobTitle' => $employee->jobTitle, 'startDate' => $employee->startDate, 'endDate' => $employee->endDate],
                    'remuneration' => [...$remuneration, 'totalRemuneration' => $this->money($taxableRemunerationCents)],
                    'deductions' => ['employeeEpf' => $remuneration['employeeEpf'], 'employeeSocso' => $remuneration['employeeSocso'],
                        'employeeEis' => $remuneration['employeeEis'], 'pcb' => $remuneration['pcb'], 'cp38' => $remuneration['cp38']],
                ],
            ];
        }

        return response()->json(['taxYear' => $year, 'employer' => $result[0]['formEA']['employer'], 'employees' => $result]);
    }

    public function saveRemuneration(Request $request, string $runId, string $employeeId): JsonResponse
    {
        $this->authorizePayroll($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $rules = ['grossWages' => ['required', 'numeric', 'min:0', 'decimal:0,2']];
        foreach (self::FIELDS as $field) {
            $rules[$field] = ['required', 'numeric', 'min:0', 'decimal:0,2'];
        }
        $data = $request->validate($rules);
        $run = DB::table('AtlasPayrollRun')->where('id', $runId)->where('accountBookId', $companyId)->first();
        abort_unless($run, 404);
        abort_if($run->status !== 'DRAFT', 409, 'Remuneration data cannot be changed after payroll approval.');
        $line = DB::table('AtlasPayrollLine')->where('payrollRunId', $runId)->where('employeeId', $employeeId)->first();
        abort_unless($line, 404);
        $grossFields = ['basicSalary', 'allowances', 'commission', 'bonus', 'overtime', 'benefitsInKind', 'livingAccommodation', 'gratuity', 'taxBorneByEmployer'];
        $componentGross = collect($grossFields)->sum(fn (string $field): int => $this->cents((string) $data[$field]));
        abort_unless($componentGross === $this->cents((string) $line->grossWages), 422, 'Reviewed remuneration components must reconcile exactly to payroll gross wages.');
        $values = array_intersect_key($data, array_flip(self::FIELDS));
        $existing = DB::table('AtlasPayrollRemuneration')->where('payrollRunId', $runId)->where('employeeId', $employeeId)->first();
        if ($existing) {
            DB::table('AtlasPayrollRemuneration')->where('id', $existing->id)->update([...$values, 'reviewedById' => $request->user()->id, 'reviewedAt' => now(), 'updatedAt' => now()]);
        } else {
            DB::table('AtlasPayrollRemuneration')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'payrollRunId' => $runId,
                'employeeId' => $employeeId, ...$values, 'reviewedById' => $request->user()->id, 'reviewedAt' => now(), 'createdAt' => now(), 'updatedAt' => now()]);
        }

        return response()->json(['saved' => true, 'reviewedAt' => now()->toISOString()]);
    }

    public function statutoryPreview(
        Request $request,
        string $runId,
        string $employeeId,
        MalaysiaStatutoryDeductionService $statutory,
        LhdnPcbCalculator2026 $pcbCalculator
    ): JsonResponse {
        $this->authorizePayroll($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $run = DB::table('AtlasPayrollRun')->where('id', $runId)->where('accountBookId', $companyId)->first();
        abort_unless($run, 404);
        abort_if($run->status !== 'DRAFT', 409, 'Statutory figures can only be previewed before payroll approval.');
        $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $employeeId)->first(['id', 'citizenship', 'countryCode', 'dateOfBirth']);
        abort_unless($employee, 404);
        abort_unless($employee->dateOfBirth, 422, 'Enter the employee date of birth before calculating age-dependent contributions.');
        $data = $request->validate([
            'grossWages' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'epfWages' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'socsoWages' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'eisWages' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'permanentResident' => ['required', 'boolean'],
            'epfMemberSince' => ['nullable', 'date_format:Y-m-d'], 'socsoEligible' => ['required', 'boolean'],
            'socsoCategory' => ['required', 'in:FIRST,SECOND'], 'eisEligible' => ['required', 'boolean'],
            'residency' => ['required', 'in:RESIDENT,NON_RESIDENT'], 'taxCategory' => ['required', 'integer', 'between:1,3'],
            'priorNetRemuneration' => ['required', 'numeric', 'min:0', 'decimal:0,2'], 'priorEpf' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'normalEpf' => ['required', 'numeric', 'min:0', 'decimal:0,2'], 'projectedMonthlyNormal' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'additionalRemuneration' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'additionalEpf' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'disabledSelfRelief' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'disabledSpouseRelief' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'qualifyingChildRelief' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'priorOptionalReliefs' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'currentOptionalReliefs' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'priorPcb' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'priorZakat' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'currentZakat' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
        ]);
        $monthEnd = Carbon::create((int) $run->year, (int) $run->month, 1)->endOfMonth();
        $age = Carbon::parse($employee->dateOfBirth)->diffInYears($monthEnd);
        $deductions = $statutory->calculate((string) $data['epfWages'], [
            'age' => $age, 'citizenship' => strtoupper((string) ($employee->citizenship ?: $employee->countryCode ?: 'MY')),
            'permanentResident' => (bool) $data['permanentResident'], 'epfMemberSince' => $data['epfMemberSince'] ?? null,
            'socsoEligible' => (bool) $data['socsoEligible'],
            'socsoCategory' => $data['socsoCategory'], 'eisEligible' => (bool) $data['eisEligible'],
        ], (int) $run->year, (int) $run->month, (string) $data['socsoWages'], (string) $data['eisWages']);
        $pcb = $pcbCalculator->calculate([
            'residency' => $data['residency'], 'taxCategory' => (int) $data['taxCategory'], 'month' => (int) $run->month,
            'priorNetRemuneration' => (string) $data['priorNetRemuneration'], 'priorEpf' => (string) $data['priorEpf'],
            'normalRemuneration' => (string) $data['grossWages'], 'normalEpf' => (string) $data['normalEpf'],
            'projectedMonthlyNormal' => (string) $data['projectedMonthlyNormal'], 'additionalRemuneration' => (string) ($data['additionalRemuneration'] ?? '0.00'),
            'additionalEpf' => (string) ($data['additionalEpf'] ?? '0.00'),
            'disabledSelfRelief' => (string) ($data['disabledSelfRelief'] ?? '0.00'), 'disabledSpouseRelief' => (string) ($data['disabledSpouseRelief'] ?? '0.00'),
            'qualifyingChildRelief' => (string) ($data['qualifyingChildRelief'] ?? '0.00'), 'priorOptionalReliefs' => (string) ($data['priorOptionalReliefs'] ?? '0.00'),
            'currentOptionalReliefs' => (string) ($data['currentOptionalReliefs'] ?? '0.00'), 'priorPcb' => (string) ($data['priorPcb'] ?? '0.00'),
            'priorZakat' => (string) ($data['priorZakat'] ?? '0.00'), 'currentZakat' => (string) ($data['currentZakat'] ?? '0.00'),
        ]);

        return response()->json(['reviewRequired' => true, 'statutory' => $deductions, 'pcb' => $pcb]);
    }

    private function authorizePayroll(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }

    private function cents(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function money(int $amount): string
    {
        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
