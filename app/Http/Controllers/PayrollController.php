<?php

namespace App\Http\Controllers;

use App\Services\Hr\PayrollWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayrollController extends Controller
{
    private const LINE_AMOUNTS = ['grossWages', 'epfEmployee', 'epfEmployer', 'socsoEmployee', 'socsoEmployer', 'eisEmployee', 'eisEmployer', 'pcb', 'cp38', 'skbbkEmployee'];

    private const TP3_AMOUNTS = ['salary', 'commission', 'bonus', 'allowance', 'petrol', 'taxExemptAllowance', 'epf', 'socso', 'eis', 'pcb', 'cp38'];

    private const CP8D_FIELDS = ['employeeCategory', 'employeeStatus', 'taxBorne', 'qualifyingChildren', 'qualifyingChildRelief', 'benefitInKind', 'livingAccommodation', 'esosBenefit', 'taxExemptBenefits', 'tp1Relief', 'zakatRelief', 'zakatPaid', 'medicalInsuranceMtd', 'medicalInsuranceCp38'];

    public function __construct(private PayrollWorkflowService $workflow) {}

    public function index(Request $request)
    {
        $book = $request->attributes->get('atlas.company');
        $companyId = $book->id;
        $year = (int) $request->query('year', now()->year);
        $statutoryYear = (int) $request->query('statutoryYear', 2025);
        abort_unless($year >= 2000 && $year <= 2100, 422);
        abort_unless($statutoryYear >= 2000 && $statutoryYear <= 2100, 422);
        $runs = DB::table('AtlasPayrollRun')->where('accountBookId', $companyId)->orderByDesc('year')->orderByDesc('month')->get();
        $runId = (string) $request->query('run', $runs->first()?->id ?? '');
        $run = $runId !== '' ? DB::table('AtlasPayrollRun')->where('accountBookId', $companyId)->where('id', $runId)->first() : null;
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('employmentStatus', 'ACTIVE')->orderBy('fullName')->get(['id', 'employeeNo', 'fullName', 'basicSalary', 'fixedAllowance', 'identityNumber', 'passportNumber', 'taxNumber']);
        $lines = $run ? DB::table('AtlasPayrollLine as l')->join('AtlasEmployee as e', 'e.id', '=', 'l.employeeId')->where('e.accountBookId', $companyId)->where('l.payrollRunId', $run->id)->orderBy('e.fullName')->get([...array_map(fn ($field) => 'l.'.$field, ['id', 'employeeId', ...self::LINE_AMOUNTS, 'source']), 'e.employeeNo', 'e.fullName']) : collect();
        $attendance = $run ? $this->attendanceSummary($companyId, $run, $employees) : ['standardHours' => 8, 'employees' => [], 'unreviewed' => 0, 'open' => 0];
        $tp3 = DB::table('AtlasPayrollOpeningBalance as b')->join('AtlasEmployee as e', function ($join): void {
            $join->on('e.id', '=', 'b.employeeId')->on('e.accountBookId', '=', 'b.accountBookId');
        })->where('b.accountBookId', $companyId)->where('b.year', $year)->orderBy('e.fullName')->get([...array_map(fn ($field) => 'b.'.$field, ['employeeId', ...self::TP3_AMOUNTS, 'source']), 'e.employeeNo', 'e.fullName']);
        $annualEmployees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->orderBy('fullName')->get(['id', 'employeeNo', 'fullName', 'employmentStatus', 'identityNumber', 'oldIdentityNumber', 'passportNumber', 'taxNumber', 'epfNumber', 'endDate']);
        $annualReports = DB::table('AtlasStatutoryAnnualReport')->where('accountBookId', $companyId)->where('year', $statutoryYear)->get(['employeeId', 'data', 'reviewedAt'])->keyBy('employeeId');
        $statutoryFilings = DB::table('AtlasStatutoryFiling')->where('accountBookId', $companyId)->where('year', $statutoryYear)->get(['formType', 'status', 'filedAt', 'receiptReference'])->keyBy('formType');

        return Inertia::render('Hr/Payroll', [
            'year' => $year, 'runs' => $runs, 'run' => $run, 'lines' => $lines,
            'employees' => $employees, 'tp3' => $tp3, 'annualEmployees' => $annualEmployees, 'annualReports' => $annualReports, 'statutoryYear' => $statutoryYear, 'statutoryFilings' => $statutoryFilings,
            'attendance' => $attendance,
            'canManage' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true),
            'canApprove' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true),
        ]);
    }

    /**
     * Approved attendance is the only clock data included in payroll summaries.
     * The OT amount is an indicative weekday estimate for human review; it is
     * never silently added to payroll or statutory figures.
     *
     * @param  Collection<int, object>  $employees
     * @return array<string, mixed>
     */
    private function attendanceSummary(string $companyId, object $run, $employees): array
    {
        $attendanceSetting = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', 'attendance-general')->value('data');
        $attendanceSetting = is_string($attendanceSetting) ? (json_decode($attendanceSetting, true) ?: []) : (is_array($attendanceSetting) ? $attendanceSetting : []);
        $payrollSetting = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', 'payroll-overtime')->value('data');
        $payrollSetting = is_string($payrollSetting) ? (json_decode($payrollSetting, true) ?: []) : (is_array($payrollSetting) ? $payrollSetting : []);
        $standardHours = min(24.0, max(1.0, (float) ($attendanceSetting['standardHours'] ?? 8)));
        $periodStart = Carbon::create((int) $run->year, (int) $run->month, 1, 0, 0, 0, 'Asia/Kuala_Lumpur')->startOfMonth();
        $periodEnd = $periodStart->copy()->addMonth();
        $attendanceStart = $periodStart->copy()->startOfWeek(Carbon::MONDAY);
        $attendanceEnd = $periodEnd->copy()->subMicrosecond()->endOfWeek(Carbon::SUNDAY)->addDay();
        $records = DB::table('AtlasHrAttendance')->where('accountBookId', $companyId)
            ->where('clockIn', '>=', $attendanceStart)->where('clockIn', '<', $attendanceEnd)
            ->where('mode', 'WORK')->get(['employeeId', 'clockIn', 'clockOut', 'workedMinutes', 'status']);
        $employeeRows = $employees->keyBy('id');
        $totals = [];
        foreach ($employees as $employee) {
            $totals[$employee->id] = [
                'employeeId' => $employee->id, 'employeeNo' => $employee->employeeNo, 'employeeName' => $employee->fullName,
                'workDays' => 0, 'approvedMinutes' => 0, 'overtimeMinutes' => 0,
                'weeklyExcessMinutes' => 0,
                'pendingRecords' => 0, 'openRecords' => 0, 'overtimeEstimate' => 0.0,
            ];
        }
        $approvedByDay = [];
        $approvedByWeek = [];
        foreach ($records as $record) {
            if (! isset($totals[$record->employeeId])) {
                continue;
            }
            $date = Carbon::parse($record->clockIn)->timezone('Asia/Kuala_Lumpur')->toDateString();
            $inPeriod = $date >= $periodStart->toDateString() && $date < $periodEnd->toDateString();
            if ($record->clockOut === null) {
                if ($inPeriod) {
                    $totals[$record->employeeId]['openRecords']++;
                }

                continue;
            }
            if ($record->status === 'PENDING') {
                if ($inPeriod) {
                    $totals[$record->employeeId]['pendingRecords']++;
                }

                continue;
            }
            if ($record->status !== 'APPROVED' || $record->workedMinutes === null) {
                continue;
            }
            $minutes = max(0, (int) $record->workedMinutes);
            $week = Carbon::parse($date)->isoWeekYear().'-'.Carbon::parse($date)->isoWeek();
            $approvedByWeek[$record->employeeId][$week] = ($approvedByWeek[$record->employeeId][$week] ?? 0) + $minutes;
            if ($inPeriod) {
                $approvedByDay[$record->employeeId][$date] = ($approvedByDay[$record->employeeId][$date] ?? 0) + $minutes;
            }
        }
        $workingDays = max(1, (int) ($payrollSetting['workingDaysPerMonth'] ?? 26));
        $rate = max(0.0, (float) ($payrollSetting['normalRate'] ?? 1.5));
        foreach ($approvedByDay as $employeeId => $days) {
            $totals[$employeeId]['workDays'] = count($days);
            foreach ($days as $minutes) {
                $totals[$employeeId]['approvedMinutes'] += $minutes;
                $totals[$employeeId]['overtimeMinutes'] += max(0, $minutes - (int) round($standardHours * 60));
            }
            $employee = $employeeRows[$employeeId];
            $wages = (float) ($employee->basicSalary ?? 0);
            if (($payrollSetting['wagesBasis'] ?? 'salary-allowance') === 'salary-allowance') {
                $wages += (float) ($employee->fixedAllowance ?? 0);
            }
            $hourlyRate = $wages / $workingDays / $standardHours;
            $totals[$employeeId]['overtimeEstimate'] = round(($totals[$employeeId]['overtimeMinutes'] / 60) * $hourlyRate * $rate, 2);
        }
        foreach ($approvedByWeek as $employeeId => $weeks) {
            foreach ($weeks as $minutes) {
                $totals[$employeeId]['weeklyExcessMinutes'] += max(0, $minutes - (45 * 60));
            }
        }

        return [
            'standardHours' => $standardHours,
            'employees' => array_values($totals),
            'unreviewed' => array_sum(array_column($totals, 'pendingRecords')),
            'open' => array_sum(array_column($totals, 'openRecords')),
        ];
    }

    public function createPeriod(Request $request)
    {
        $bookId = $request->attributes->get('atlas.company')->id;
        $this->assertPayrollAccess($request);
        $run = $this->workflow->openPeriod($bookId, $request->user()->id, $request->all());

        return redirect()->route('payroll.index', ['run' => $run->id])->with('success', 'Payroll period opened. Enter reviewed figures before approval.');
    }

    public function saveLine(Request $request, string $runId)
    {
        $this->assertPayrollAccess($request);
        $bookId = $request->attributes->get('atlas.company')->id;
        $this->workflow->saveLine($bookId, [...$request->all(), 'runId' => $runId]);

        return back()->with('success', 'Reviewed payroll line saved.');
    }

    public function saveBatchLines(Request $request, string $runId)
    {
        $this->assertPayrollAccess($request);
        $rules = ['rows' => ['required', 'array', 'min:1', 'max:1000'], 'rows.*.employeeNo' => ['required', 'string', 'max:50']];
        foreach (self::LINE_AMOUNTS as $field) {
            $rules['rows.*.'.$field] = ['required', 'numeric', 'min:0', 'decimal:0,2'];
        }
        $data = $request->validate($rules);
        $companyId = $request->attributes->get('atlas.company')->id;
        $run = DB::table('AtlasPayrollRun')->where('id', $runId)->where('accountBookId', $companyId)->first();
        abort_unless($run, 404);
        abort_if($run->status !== 'DRAFT', 409, 'Approved payroll is locked.');
        $numbers = collect($data['rows'])->pluck('employeeNo')->map(fn ($value) => trim($value));
        abort_if($numbers->unique()->count() !== $numbers->count(), 422, 'The payroll file contains duplicate employees.');
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->whereIn('employeeNo', $numbers)->get(['id', 'employeeNo'])->keyBy('employeeNo');
        abort_if($employees->count() !== $numbers->count(), 422, 'One or more employee numbers are not in this company register.');
        foreach ($data['rows'] as $row) {
            $deductions = collect(['epfEmployee', 'socsoEmployee', 'eisEmployee', 'pcb', 'cp38', 'skbbkEmployee'])->sum(fn ($field) => (float) $row[$field]);
            abort_if($deductions > (float) $row['grossWages'], 422, trim($row['employeeNo']).': employee deductions exceed gross wages.');
        }
        DB::transaction(function () use ($data, $employees, $runId): void {
            foreach ($data['rows'] as $row) {
                $employeeId = $employees[trim($row['employeeNo'])]->id;
                $values = array_intersect_key($row, array_flip(self::LINE_AMOUNTS));
                $existing = DB::table('AtlasPayrollLine')->where('payrollRunId', $runId)->where('employeeId', $employeeId)->first();
                $values += ['source' => 'IMPORT_REVIEWED', 'updatedAt' => now()];
                if ($existing) {
                    DB::table('AtlasPayrollLine')->where('id', $existing->id)->update($values);
                } else {
                    DB::table('AtlasPayrollLine')->insert(['id' => (string) Str::uuid(), 'payrollRunId' => $runId, 'employeeId' => $employeeId, ...$values, 'createdAt' => now()]);
                }
            }
        });

        return back()->with('success', 'Batch payroll figures imported and saved. Review the employee rows before approval.');
    }

    public function saveTp3(Request $request)
    {
        $this->assertPayrollAccess($request);
        $rules = ['year' => ['required', 'integer', 'between:2000,2100'], 'rows' => ['required', 'array', 'min:1', 'max:1000'], 'rows.*.employeeNo' => ['required', 'string', 'max:50']];
        foreach (self::TP3_AMOUNTS as $field) {
            $rules['rows.*.'.$field] = ['nullable', 'numeric', 'min:0', 'decimal:0,2'];
        }
        $data = $request->validate($rules);
        $companyId = $request->attributes->get('atlas.company')->id;
        $employeeNos = collect($data['rows'])->pluck('employeeNo')->map(fn ($v) => trim($v));
        abort_if($employeeNos->unique()->count() !== $employeeNos->count(), 422, 'TP3 contains duplicate employee numbers.');
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->whereIn('employeeNo', $employeeNos)->get(['id', 'employeeNo'])->keyBy('employeeNo');
        abort_if($employees->count() !== $employeeNos->count(), 422, 'One or more employee numbers are not in this company register.');
        DB::transaction(function () use ($data, $employees, $companyId): void {
            foreach ($data['rows'] as $row) {
                $employeeId = $employees[trim($row['employeeNo'])]->id;
                $values = collect(self::TP3_AMOUNTS)->mapWithKeys(fn ($field) => [$field => (float) ($row[$field] ?? 0)])->all();
                $existing = DB::table('AtlasPayrollOpeningBalance')->where('accountBookId', $companyId)->where('employeeId', $employeeId)->where('year', $data['year'])->first();
                $values += ['source' => 'TP3_REVIEWED', 'updatedAt' => now()];
                if ($existing) {
                    DB::table('AtlasPayrollOpeningBalance')->where('id', $existing->id)->update($values);
                } else {
                    DB::table('AtlasPayrollOpeningBalance')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'employeeId' => $employeeId, 'year' => $data['year'], ...$values, 'createdAt' => now()]);
                }
            }
        });

        return back()->with('success', 'TP3 opening balances saved for review.');
    }

    public function saveAnnualData(Request $request)
    {
        $this->assertPayrollAccess($request);
        $rules = ['year' => ['required', 'integer', 'between:2000,2025'], 'rows' => ['required', 'array', 'min:1', 'max:1000'], 'rows.*.employeeNo' => ['required', 'string', 'max:50']];
        foreach (self::CP8D_FIELDS as $field) {
            $rules['rows.*.'.$field] = ['required', 'numeric', 'min:0', 'decimal:0,2'];
        }
        $rules['rows.*.employeeCategory'] = ['required', 'integer', 'between:1,3'];
        $rules['rows.*.employeeStatus'] = ['required', 'integer', 'between:1,6'];
        $rules['rows.*.taxBorne'] = ['required', 'integer', 'between:1,2'];
        $rules['rows.*.qualifyingChildren'] = ['required', 'integer', 'between:0,99'];
        $data = $request->validate($rules);
        $companyId = $request->attributes->get('atlas.company')->id;
        $numbers = collect($data['rows'])->pluck('employeeNo')->map(fn ($value) => trim($value));
        abort_if($numbers->unique()->count() !== $numbers->count(), 422, 'CP8D contains duplicate employee numbers.');
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->whereIn('employeeNo', $numbers)->get(['id', 'employeeNo'])->keyBy('employeeNo');
        abort_if($employees->count() !== $numbers->count(), 422, 'One or more CP8D employees are not in this company register.');
        DB::transaction(function () use ($data, $employees, $companyId, $request): void {
            foreach ($data['rows'] as $row) {
                $employeeId = $employees[trim($row['employeeNo'])]->id;
                $existing = DB::table('AtlasStatutoryAnnualReport')->where('accountBookId', $companyId)->where('employeeId', $employeeId)->where('year', $data['year'])->first();
                $values = ['data' => json_encode(array_intersect_key($row, array_flip(self::CP8D_FIELDS))), 'reviewedById' => $request->user()->id, 'reviewedAt' => now(), 'updatedAt' => now()];
                if ($existing) {
                    DB::table('AtlasStatutoryAnnualReport')->where('id', $existing->id)->update($values);
                } else {
                    DB::table('AtlasStatutoryAnnualReport')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'employeeId' => $employeeId, 'year' => $data['year'], ...$values, 'createdAt' => now()]);
                }
            }
        });

        return back()->with('success', 'CP8D annual particulars saved and marked as reviewed.');
    }

    public function saveFiling(Request $request)
    {
        $this->assertPayrollAccess($request);
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:2000,2100'],
            'formType' => ['required', 'in:FORM_E,CP8D'],
            'status' => ['required', 'in:PREPARING,READY,SUBMITTED'],
            'filedAt' => ['nullable', 'required_if:status,SUBMITTED', 'date_format:Y-m-d'],
            'receiptReference' => ['nullable', 'required_if:status,SUBMITTED', 'string', 'max:120'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;
        $existing = DB::table('AtlasStatutoryFiling')->where('accountBookId', $companyId)->where('year', $data['year'])->where('formType', $data['formType'])->first();
        $values = ['status' => $data['status'], 'filedAt' => $data['status'] === 'SUBMITTED' ? $data['filedAt'] : null,
            'receiptReference' => $data['status'] === 'SUBMITTED' ? trim($data['receiptReference']) : null,
            'updatedById' => $request->user()->id, 'updatedAt' => now()];
        if ($existing) {
            DB::table('AtlasStatutoryFiling')->where('id', $existing->id)->update($values);
        } else {
            DB::table('AtlasStatutoryFiling')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                'year' => $data['year'], 'formType' => $data['formType'], 'createdAt' => now(), ...$values]);
        }

        return back()->with('success', $data['formType'].' filing status saved.');
    }

    public function approve(Request $request, string $runId)
    {
        $this->assertPayrollAccess($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($request, $runId, $companyId): void {
            $run = DB::table('AtlasPayrollRun')->where('id', $runId)->where('accountBookId', $companyId)->lockForUpdate()->first();
            abort_unless($run, 404);
            abort_if($run->status !== 'DRAFT', 409, 'This period is already approved.');
            abort_if($run->createdById === $request->user()->id, 403, 'A second authorized user must approve payroll.');
            abort_if(DB::table('AtlasPayrollLine as line')->join('AtlasEmployee as employee', 'employee.id', '=', 'line.employeeId')
                ->where('line.payrollRunId', $runId)->where('employee.accountBookId', '!=', $companyId)->exists(), 422, 'Payroll contains an employee from another agency.');
            $count = DB::table('AtlasPayrollLine as l')->join('AtlasEmployee as e', 'e.id', '=', 'l.employeeId')->where('e.accountBookId', $companyId)->where('l.payrollRunId', $runId)->where(function ($q) {
                $q->whereNull('e.identityNumber')->whereNull('e.passportNumber')->orWhere('e.fullName', '');
            })->count();
            abort_if($count > 0, 422, 'Every employee needs a name and identity or passport number before approval.');
            abort_if(! DB::table('AtlasPayrollLine')->where('payrollRunId', $runId)->exists(), 422, 'Add reviewed payroll lines before approval.');
            DB::table('AtlasPayrollRun')->where('id', $runId)->update(['status' => 'APPROVED', 'approvedById' => $request->user()->id, 'approvedAt' => now(), 'updatedAt' => now()]);
        });

        return back()->with('success', 'Payroll period approved by a second user. Statutory exports are now available.');
    }

    public function export(Request $request, string $runId, string $kind): StreamedResponse
    {
        abort_unless(in_array($kind, ['pcb', 'socso-eis', 'epf-borang-a'], true), 404);
        $bookId = $request->attributes->get('atlas.company')->id;
        $run = DB::table('AtlasPayrollRun')->where('id', $runId)->where('accountBookId', $bookId)->first();
        abort_unless($run, 404);
        abort_unless($run->status === 'APPROVED', 409, 'A second user must approve payroll before export.');
        abort_if($kind !== 'epf-borang-a' && (int) $run->year !== 2026, 422, 'The PCB / PERKESO text layouts currently available in Atlas are versioned for 2026 only.');
        $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $bookId)->first();
        abort_unless($profile, 422, 'Complete the company profile first.');
        $lines = DB::table('AtlasPayrollLine as l')->join('AtlasEmployee as e', 'e.id', '=', 'l.employeeId')->where('e.accountBookId', $bookId)->where('l.payrollRunId', $runId)->get(['l.*', 'e.employeeNo', 'e.fullName', 'e.taxNumber', 'e.identityNumber', 'e.oldIdentityNumber', 'e.passportNumber', 'e.countryCode', 'e.socsoNumber', 'e.epfNumber']);
        if ($kind === 'epf-borang-a') {
            $rows = $lines->filter(fn ($line) => (float) $line->epfEmployee + (float) $line->epfEmployer > 0);
            abort_if($rows->isEmpty(), 422, 'No EPF contributions exist for this period.');
            $csv = fopen('php://temp', 'r+');
            fputcsv($csv, ['Member No', 'IC No', 'Name', 'Wages', 'Employer Share', 'Employee Share']);
            foreach ($rows as $line) {
                $memberNo = trim((string) $line->epfNumber);
                abort_if($memberNo === '', 422, $line->fullName.' is missing an EPF member number.');
                $identity = preg_replace('/[^0-9]/', '', $line->identityNumber ?? '');
                abort_if(strlen($identity) !== 12, 422, $line->fullName.' needs a 12-digit identity number for the KWSP Borang A CSV.');
                fputcsv($csv, [$memberNo, substr($identity, 0, 6).'-'.substr($identity, 6, 2).'-'.substr($identity, 8, 4), $line->fullName, number_format((float) $line->grossWages, 2, '.', ''), number_format((float) $line->epfEmployer, 0, '.', ''), number_format((float) $line->epfEmployee, 0, '.', '')]);
            }
            rewind($csv);
            $content = stream_get_contents($csv);
            fclose($csv);
            $filename = 'KWSP_Borang_A_'.$run->year.'_'.str_pad((string) $run->month, 2, '0', STR_PAD_LEFT).'.csv';
        } elseif ($kind === 'pcb') {
            $employer = $this->digits($profile->lhdnEmployerNumber ?? '', 10, 'LHDN employer E number');
            $rows = $lines->filter(fn ($line) => (float) $line->pcb > 0 || (float) $line->cp38 > 0);
            abort_if($rows->isEmpty(), 422, 'No PCB or CP38 deductions exist for this period.');
            $sumPcb = $rows->sum(fn ($line) => (float) $line->pcb);
            $sumCp38 = $rows->sum(fn ($line) => (float) $line->cp38);
            $content = 'H'.$employer.$employer.$run->year.str_pad((string) $run->month, 2, '0', STR_PAD_LEFT).$this->cents($sumPcb, 10).str_pad((string) $rows->where('pcb', '>', 0)->count(), 5, '0', STR_PAD_LEFT).$this->cents($sumCp38, 10).str_pad((string) $rows->where('cp38', '>', 0)->count(), 5, '0', STR_PAD_LEFT);
            abort_unless(strlen($content) === 57, 422, 'PCB header validation failed.');
            foreach ($rows as $line) {
                $ic = str_replace('-', '', $line->identityNumber ?? '');
                $passport = $line->passportNumber ?? '';
                abort_if(! $ic && ! $passport, 422, $line->fullName.' needs IC or passport details.');
                $country = $passport ? $this->fixed($line->countryCode ?? '', 2, 'Passport country') : '  ';
                $detail = 'D'.$this->digits($line->taxNumber ?? '', 11, $line->fullName.' TIN').$this->fixed($line->fullName, 60, 'Employee name').$this->fixed($line->oldIdentityNumber ?? '', 12, 'Old identity number').str_pad($ic, 12).$this->fixed($passport, 12, 'Passport').$country.$this->cents($line->pcb, 8).$this->cents($line->cp38, 8).$this->fixed($line->employeeNo, 10, 'Employee number');
                abort_unless(strlen($detail) === 136, 422, 'PCB detail row validation failed.');
                $content .= "\r\n".$detail;
            }
            $filename = $employer.str_pad((string) $run->month, 2, '0', STR_PAD_LEFT).'_'.$run->year.'.txt';
        } else {
            abort_if(empty($profile->socsoEmployerCode), 422, 'Enter the PERKESO employer code in Company profile.');
            $employer = $this->fixed($profile->socsoEmployerCode, 12, 'PERKESO employer code');
            $reg = $this->fixed($profile->registrationNumber ?? '', 20, 'Company registration number');
            $rows = $lines->filter(fn ($line) => (float) $line->socsoEmployee + (float) $line->socsoEmployer + (float) $line->eisEmployee + (float) $line->eisEmployer + (float) $line->skbbkEmployee > 0);
            abort_if($rows->isEmpty(), 422, 'No SOCSO or EIS contributions exist for this period.');
            $content = '';
            foreach ($rows as $line) {
                $id = str_replace('-', '', $line->identityNumber ?: ($line->socsoNumber ?? ''));
                abort_if($id === '', 422, $line->fullName.' is missing a PERKESO identity.');
                $detail = $employer.$reg.$this->fixed($id, 12, 'PERKESO employee ID').$this->fixed($line->fullName, 150, 'Employee name').str_pad((string) $run->month, 2, '0', STR_PAD_LEFT).$run->year.$this->cents($line->grossWages, 14).$this->cents($line->socsoEmployer, 6).$this->cents($line->socsoEmployee, 6).$this->cents($line->eisEmployer, 6).$this->cents($line->eisEmployee, 6).$this->cents($line->skbbkEmployee, 6).str_repeat(' ', 34);
                abort_unless(strlen($detail) === 278, 422, 'PERKESO row validation failed.');
                $content .= ($content === '' ? '' : "\r\n").$detail;
            }
            $filename = 'PERKESO_'.$run->year.'_'.str_pad((string) $run->month, 2, '0', STR_PAD_LEFT).'.txt';
        }

        return response()->streamDownload(fn () => print ($content.(str_ends_with($filename, '.txt') ? "\r\n" : '')), $filename, ['Content-Type' => str_ends_with($filename, '.csv') ? 'text/csv; charset=UTF-8' : 'text/plain; charset=US-ASCII']);
    }

    public function exportCp8d(Request $request, int $year): StreamedResponse
    {
        abort_unless($year === 2025, 422, 'Atlas currently exports the official CP8D Pin 2025 layout for remuneration year 2025 only. Use the LHDN portal for another remuneration year until its official layout is released and verified.');
        $this->assertPayrollAccess($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first();
        abort_unless($profile, 422, 'Complete the company profile first.');
        $employerNo = $this->digits($profile->lhdnEmployerNumber ?? '', 10, 'LHDN employer E number');
        $runs = DB::table('AtlasPayrollRun')->where('accountBookId', $companyId)->where('year', $year)->get();
        abort_unless($runs->count() === 12 && $runs->every(fn ($run) => $run->status === 'APPROVED'), 422, 'CP8D needs all 12 monthly payroll periods approved for the remuneration year.');
        $rows = DB::table('AtlasEmployee as e')->join('AtlasPayrollLine as l', 'l.employeeId', '=', 'e.id')
            ->join('AtlasPayrollRun as r', 'r.id', '=', 'l.payrollRunId')->where('e.accountBookId', $companyId)->where('r.accountBookId', $companyId)->where('r.year', $year)
            ->selectRaw('e.id as employeeId, e.employeeNo, e.fullName, e.taxNumber, e.identityNumber, e.oldIdentityNumber, e.passportNumber, e.endDate, SUM(l.grossWages) as gross, SUM(l.epfEmployee) as epf, SUM(l.socsoEmployee) as socso, SUM(l.pcb) as pcb, SUM(l.cp38) as cp38')
            ->groupBy('e.id', 'e.employeeNo', 'e.fullName', 'e.taxNumber', 'e.identityNumber', 'e.oldIdentityNumber', 'e.passportNumber', 'e.endDate')->orderBy('e.fullName')->get();
        abort_if($rows->isEmpty(), 422, 'No annual payroll data is available.');
        $annual = DB::table('AtlasStatutoryAnnualReport')->where('accountBookId', $companyId)->where('year', $year)->get()->keyBy('employeeId');
        $content = '';
        foreach ($rows as $index => $employee) {
            $report = $annual->get($employee->employeeId);
            abort_unless($report && $report->reviewedAt, 422, $employee->fullName.' needs reviewed annual CP8D particulars before export.');
            $data = json_decode($report->data, true) ?: [];
            $identity = preg_replace('/[^A-Za-z0-9]/', '', $employee->identityNumber ?: ($employee->oldIdentityNumber ?: $employee->passportNumber ?: '000000000000'));
            abort_if(strlen($identity) > 12, 422, $employee->fullName.' identity or passport number exceeds the CP8D 12-character limit.');
            $tin = trim((string) ($employee->taxNumber ?? ''));
            abort_if($tin !== '' && ! preg_match('/^\d{11}$/', $tin), 422, $employee->fullName.' TIN must be 11 digits, or blank when the employee has no TIN.');
            $endDate = $employee->endDate && Carbon::parse($employee->endDate)->year === $year ? Carbon::parse($employee->endDate)->format('d-m-Y') : '';
            $fields = [
                $employee->fullName, $tin, $identity, $data['employeeCategory'], $data['employeeStatus'], $endDate,
                $data['taxBorne'], $data['qualifyingChildren'], (int) $data['qualifyingChildRelief'], (int) floor((float) $employee->gross),
                (int) $data['benefitInKind'], (int) $data['livingAccommodation'], (int) $data['esosBenefit'], (int) $data['taxExemptBenefits'],
                (int) $data['tp1Relief'], (int) $employee->epf, number_format((float) $data['zakatRelief'], 2, '.', ''),
                number_format((float) $data['zakatPaid'], 2, '.', ''), number_format((float) $employee->pcb + (float) $employee->cp38, 2, '.', ''),
                (int) floor((float) $data['medicalInsuranceMtd']), (int) floor((float) $data['medicalInsuranceCp38']), (int) $employee->socso,
            ];
            $maxLengths = [60, 11, 12, 1, 1, 10, 1, 2, 11, 11, 11, 11, 11, 11, 11, 11, 11, 11, 11, 6, 6, 6];
            foreach ($fields as $fieldIndex => $field) {
                abort_if(str_contains((string) $field, '|') || str_contains((string) $field, "\r") || str_contains((string) $field, "\n"), 422, 'A CP8D field contains a reserved delimiter or line break.');
                abort_if(mb_strlen((string) $field) > $maxLengths[$fieldIndex], 422, 'CP8D field '.($fieldIndex + 1).' exceeds the official Pin 2025 length.');
            }
            $content .= ($index ? "\r\n" : '').implode('|', $fields);
        }
        $filename = 'P'.$employerNo.'_'.$year.'.txt';

        return response()->streamDownload(fn () => print ($content."\r\n"), $filename, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    private function assertPayrollAccess(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }

    private function digits(string $value, int $length, string $label): string
    {
        $clean = preg_replace('/^[A-Za-z]+|[\s-]/', '', $value);
        abort_unless(preg_match('/^\d+$/', $clean) && strlen($clean) <= $length, 422, $label.' must contain at most '.$length.' digits.');

        return str_pad($clean, $length, '0', STR_PAD_LEFT);
    }

    private function cents(float|string $amount, int $length): string
    {
        $value = (string) round((float) $amount * 100);
        abort_if(strlen($value) > $length, 422, 'Amount exceeds the statutory file field width.');

        return str_pad($value, $length, '0', STR_PAD_LEFT);
    }

    private function fixed(string $value, int $length, string $label): string
    {
        abort_unless(preg_match('/^[\x20-\x7E]*$/', $value) && strlen($value) <= $length, 422, $label.' must be plain text of at most '.$length.' characters.');

        return str_pad($value, $length);
    }
}
