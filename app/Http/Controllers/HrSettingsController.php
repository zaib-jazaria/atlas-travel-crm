<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

final class HrSettingsController extends Controller
{
    private const TABS = [
        'leave' => ['general' => ['General', 'leave-general'], 'policies' => ['Leave Policies', 'leave-policies'], 'approval' => ['Leave Approval', 'leave-approval']],
        'payroll' => ['general' => ['General Payroll', 'payroll-general'], 'statutory' => ['Statutory details', 'payroll-statutory'], 'epf' => ['EPF', 'payroll-epf'], 'overtime' => ['Overtime', 'payroll-overtime'], 'payslip' => ['Payslip', 'payroll-payslip'], 'import' => ['Batch Import', null]],
        'claims' => ['general' => ['General Claims', 'claims-general'], 'fields' => ['Custom Fields', 'claims-custom-fields'], 'approval' => ['Approval Workflows', 'claims-approval']],
        'attendance' => ['general' => ['General Attendance', 'attendance-general'], 'rules' => ['Clock-in Rules', 'attendance-visits']],
        'forms' => ['forms' => ['Forms', null]],
    ];

    private const TITLES = ['leave' => 'Leave Settings', 'payroll' => 'Payroll Settings', 'claims' => 'Claims Settings', 'attendance' => 'Attendance Settings', 'forms' => 'Forms'];

    public function show(Request $request, string $section, string $tab): InertiaResponse
    {
        $this->authorizeSettings($request);
        [$tabLabel, $key] = $this->tabDefinition($section, $tab);
        $companyId = $request->attributes->get('atlas.company')->id;

        if ($section === 'forms' && $tab === 'forms') {
            $year = (int) $request->query('year', now()->year);
            abort_unless($year >= 2000 && $year <= now()->year + 1, 422);
            $form = (string) $request->query('form', 'ea');
            $formTypes = [
                'ea' => 'EA Forms', 'form-e' => 'Form E', 'pcb2' => 'PCB2(II)', 'cp21' => 'CP21',
                'cp22' => 'CP22', 'cp22a' => 'CP22A', 'cp22b' => 'CP22B',
            ];
            abort_unless(isset($formTypes[$form]), 404);
            $runs = DB::table('AtlasPayrollRun')->where('accountBookId', $companyId)->where('year', $year)->get(['id', 'month', 'status']);
            $totals = DB::table('AtlasPayrollLine as line')
                ->join('AtlasPayrollRun as run', 'run.id', '=', 'line.payrollRunId')
                ->where('run.accountBookId', $companyId)->where('run.year', $year)->where('run.status', 'APPROVED')
                ->selectRaw('line."employeeId", SUM(line."grossWages") as "grossWages", SUM(line."epfEmployee") as "employeeEpf", SUM(line."socsoEmployee") as "employeeSocso", SUM(line."eisEmployee") as "employeeEis", SUM(line."pcb") as "pcb", SUM(line."cp38") as "cp38", COUNT(DISTINCT run."month") as "paidMonths"')
                ->groupBy('line.employeeId')->get()->keyBy('employeeId');
            $annualReports = DB::table('AtlasStatutoryAnnualReport')->where('accountBookId', $companyId)->where('year', $year)->get(['employeeId', 'reviewedAt'])->keyBy('employeeId');
            $employees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->orderBy('fullName')
                ->get(['id', 'employeeNo', 'fullName', 'taxNumber', 'identityNumber', 'employmentStatus', 'startDate', 'endDate'])
                ->map(function (object $employee) use ($totals, $annualReports): array {
                    $total = $totals->get($employee->id);

                    return [
                        'id' => $employee->id, 'employeeNo' => $employee->employeeNo, 'fullName' => $employee->fullName,
                        'taxNumber' => $employee->taxNumber, 'identityNumber' => $employee->identityNumber,
                        'employmentStatus' => $employee->employmentStatus, 'startDate' => $employee->startDate, 'endDate' => $employee->endDate,
                        'grossWages' => (float) ($total->grossWages ?? 0), 'employeeEpf' => (float) ($total->employeeEpf ?? 0),
                        'employeeSocso' => (float) ($total->employeeSocso ?? 0), 'employeeEis' => (float) ($total->employeeEis ?? 0),
                        'pcb' => (float) ($total->pcb ?? 0), 'cp38' => (float) ($total->cp38 ?? 0), 'paidMonths' => (int) ($total->paidMonths ?? 0),
                        'annualParticularsReviewed' => (bool) ($annualReports->get($employee->id)?->reviewedAt),
                    ];
                })->values();
            $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first(['name', 'tin', 'registrationNumber', 'lhdnEmployerNumber', 'legalAddress1', 'legalAddress2', 'legalCity', 'legalState', 'legalPostCode', 'mailingAddress1', 'mailingCity', 'mailingState', 'mailingPostCode']);
            $filings = DB::table('AtlasStatutoryFiling')->where('accountBookId', $companyId)->where('year', $year)->get(['formType', 'status', 'filedAt', 'receiptReference'])->keyBy('formType');

            return Inertia::render('Hr/PayrollForms', [
                'section' => $section, 'tab' => $tab, 'title' => self::TITLES[$section], 'tabLabel' => $tabLabel,
                'tabs' => collect(self::TABS[$section])->map(fn (array $definition, string $slug): array => ['key' => $slug, 'label' => $definition[0]])->values(),
                'formTypes' => collect($formTypes)->map(fn (string $label, string $slug): array => ['key' => $slug, 'label' => $label])->values(),
                'form' => $form, 'year' => $year, 'currentYear' => now()->year, 'runs' => $runs,
                'employees' => $employees, 'employer' => $profile, 'filings' => $filings,
                'canManage' => true,
            ]);
        }

        if ($section === 'payroll' && $tab === 'import') {
            $runs = DB::table('AtlasPayrollRun')->where('accountBookId', $companyId)->where('status', 'DRAFT')
                ->orderByDesc('year')->orderByDesc('month')->get(['id', 'year', 'month', 'status']);
            $selectedRunId = (string) $request->query('run', $runs->first()?->id ?? '');
            $selectedRun = $runs->firstWhere('id', $selectedRunId);

            return Inertia::render('Hr/PayrollImport', [
                'section' => $section,
                'tab' => $tab,
                'title' => self::TITLES[$section],
                'tabLabel' => $tabLabel,
                'tabs' => collect(self::TABS[$section])->map(fn (array $definition, string $slug): array => ['key' => $slug, 'label' => $definition[0]])->values(),
                'runs' => $runs,
                'selectedRunId' => $selectedRun?->id,
                'canManage' => true,
            ]);
        }

        $raw = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', $key)->value('data');
        $settings = is_string($raw) ? json_decode($raw, true) : $raw;
        if ($section === 'payroll' && $tab === 'statutory') {
            $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first(['lhdnEmployerNumber', 'epfEmployerNumber', 'socsoEmployerCode']);
            $settings = [
                'lhdnEmployerNumber' => $profile->lhdnEmployerNumber ?? '',
                'epfEmployerNumber' => $profile->epfEmployerNumber ?? '',
                'socsoEmployerCode' => $profile->socsoEmployerCode ?? '',
            ];
        }

        return Inertia::render('Hr/Settings', [
            'section' => $section,
            'tab' => $tab,
            'title' => self::TITLES[$section],
            'tabLabel' => $tabLabel,
            'tabs' => collect(self::TABS[$section])->map(fn (array $definition, string $slug): array => ['key' => $slug, 'label' => $definition[0]])->values(),
            'settings' => is_array($settings) ? $settings : $this->defaults($section, $tab),
            'supervisors' => $this->supervisors($companyId),
        ]);
    }

    public function update(Request $request, string $section, string $tab): RedirectResponse
    {
        $this->authorizeSettings($request);
        abort_unless(! ($section === 'payroll' && $tab === 'import') && ! ($section === 'forms' && $tab === 'forms'), 404);
        [, $key] = $this->tabDefinition($section, $tab);
        $validated = $request->validate($this->rules($section, $tab));
        $companyId = $request->attributes->get('atlas.company')->id;
        $this->validateCompanyUsers($validated, $companyId, $section, $tab);
        if ($section === 'payroll' && $tab === 'statutory') {
            $profile = DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->first(['id']);
            if ($profile) {
                DB::table('TravelCompanyProfile')->where('accountBookId', $companyId)->update([...$validated, 'updatedAt' => now()]);
            } else {
                $company = DB::table('AccountBook')->where('id', $companyId)->first(['name']);
                DB::table('TravelCompanyProfile')->insert([
                    'id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'name' => $company->name ?? 'Company',
                    'verificationStatus' => 'NEW', 'mailingCountry' => 'Malaysia', 'createdAt' => now(), 'updatedAt' => now(), ...$validated,
                ]);
            }

            return back()->with('success', $this->tabDefinition($section, $tab)[0].' saved.');
        }
        $existing = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', $key)->first(['id']);
        $now = now();

        if ($existing) {
            DB::table('AtlasHrSetting')->where('id', $existing->id)->where('accountBookId', $companyId)->update(['data' => json_encode($validated, JSON_THROW_ON_ERROR), 'updatedAt' => $now]);
        } else {
            DB::table('AtlasHrSetting')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'key' => $key,
                'data' => json_encode($validated, JSON_THROW_ON_ERROR), 'updatedAt' => $now]);
        }

        return back()->with('success', $this->tabDefinition($section, $tab)[0].' saved.');
    }

    private function rules(string $section, string $tab): array
    {
        $prefix = match ($section) {
            'leave' => match ($tab) {
                'general' => ['yearStartMonth' => ['required', 'integer', 'between:1,12'], 'customMessage' => ['nullable', 'string', 'max:2000'], 'notifyEmployee' => ['required', 'boolean'], 'notifyManager' => ['required', 'boolean'], 'sharedCalendar' => ['required', 'in:EVERYONE,DEPARTMENT,NOBODY'], 'includeTerminated' => ['required', 'boolean'], 'allowCarryForwardRequest' => ['required', 'boolean']],
                'policies' => ['accrualBasis' => ['required', 'in:full,accrual,first-year-accrual'], 'roundingDirection' => ['required', 'in:down,up'], 'roundingUnit' => ['required', 'numeric', 'in:0.5,1'], 'minimumNoticeDays' => ['required', 'integer', 'between:0,365'], 'policies' => ['required', 'array', 'min:1', 'max:40'], 'policies.*.name' => ['required', 'string', 'max:80'], 'policies.*.entitlementDays' => ['nullable', 'numeric', 'between:0,365'], 'policies.*.attachmentRequired' => ['required', 'boolean'], 'policies.*.enabled' => ['required', 'boolean']],
                default => $this->approvalRules(),
            },
            'payroll' => match ($tab) {
                'general' => ['signatoryUserId' => ['nullable', 'uuid'], 'standardHours' => ['required', 'numeric', 'between:1,24'], 'showZeroNetPay' => ['required', 'boolean'], 'showSignature' => ['required', 'boolean'], 'hrdfApplicable' => ['required', 'boolean'], 'hrdfPercent' => ['required', 'numeric', 'between:0,100'], 'asnbApplicable' => ['required', 'boolean'], 'cyclesPerMonth' => ['required', 'integer', 'in:1,2']],
                'statutory' => ['lhdnEmployerNumber' => ['nullable', 'string', 'max:40'], 'epfEmployerNumber' => ['nullable', 'string', 'max:40'], 'socsoEmployerCode' => ['nullable', 'string', 'max:40']],
                'epf' => ['employerRateMode' => ['required', 'in:standard,additional,fixed'], 'employerAddOnPercent' => ['required', 'numeric', 'between:0,100'], 'voluntaryExcessMethod' => ['required', 'in:table-minimum,percentage']],
                'overtime' => ['normalRate' => ['required', 'numeric', 'between:0,10'], 'publicHolidayRate' => ['required', 'numeric', 'between:0,10'], 'extraRate' => ['required', 'numeric', 'between:0,10'], 'customRates' => ['nullable', 'array', 'max:20'], 'customRates.*.name' => ['required', 'string', 'max:80'], 'customRates.*.rate' => ['required', 'numeric', 'between:0,10'], 'workingDaysPerMonth' => ['required', 'integer', 'between:1,31'], 'wagesBasis' => ['required', 'in:salary-allowance,basic-salary'], 'rounding' => ['required', 'in:up,down,none']],
                'payslip' => ['format' => ['required', 'in:A4_YTD,A4_NO_YTD'], 'enableSignature' => ['required', 'boolean'], 'showOvertime' => ['required', 'boolean'], 'showLeaveBalance' => ['required', 'boolean'], 'includePaymentDate' => ['required', 'boolean'], 'includeCutoffPeriod' => ['required', 'boolean'], 'showEpfAddon' => ['required', 'boolean'], 'showHrdf' => ['required', 'boolean'], 'showRemarks' => ['required', 'boolean'], 'includeRecommendationEmail' => ['required', 'boolean'], 'allPayslipsDelivery' => ['required', 'in:email,profile']],
                default => $this->approvalRules(),
            },
            'claims' => match ($tab) {
                'general' => ['requireAttachment' => ['required', 'boolean'], 'mileageEnabled' => ['required', 'boolean'], 'mileageCategory' => ['nullable', 'string', 'max:80'], 'mileageRate' => ['nullable', 'numeric', 'between:0,1000'], 'limitCutoffDay' => ['required', 'integer', 'between:1,28'], 'categories' => ['required', 'array', 'min:1', 'max:40'], 'categories.*.name' => ['required', 'string', 'max:80'], 'categories.*.transactionLimit' => ['nullable', 'numeric', 'min:0'], 'categories.*.monthlyLimit' => ['nullable', 'numeric', 'min:0'], 'categories.*.yearlyLimit' => ['nullable', 'numeric', 'min:0'], 'categories.*.enabled' => ['required', 'boolean']],
                'fields' => ['fields' => ['present', 'array', 'max:20'], 'fields.*.name' => ['required', 'string', 'max:80'], 'fields.*.type' => ['required', 'in:text,number,date'], 'fields.*.required' => ['required', 'boolean'], 'fields.*.enabled' => ['required', 'boolean']],
                default => $this->approvalRules(),
            },
            'attendance' => match ($tab) {
                'general' => ['autoApproveClockOut' => ['required', 'boolean'], 'standardHours' => ['required', 'numeric', 'between:1,24'], 'weekendDays' => ['required', 'array', 'max:2'], 'weekendDays.*' => ['required', 'integer', 'between:0,6'], 'timeRoundingMinutes' => ['required', 'integer', 'in:0,5,10,15,30'], 'allowManualEntry' => ['required', 'boolean']],
                'rules' => ['clockInStart' => ['nullable', 'date_format:H:i'], 'clockInEnd' => ['nullable', 'date_format:H:i'], 'clockOutStart' => ['nullable', 'date_format:H:i'], 'clockOutEnd' => ['nullable', 'date_format:H:i'], 'lateGraceMinutes' => ['required', 'integer', 'between:0,240'], 'requireNoteForManualEntry' => ['required', 'boolean'], 'allowRemoteClockIn' => ['required', 'boolean']],
                default => $this->approvalRules(),
            },
            default => throw ValidationException::withMessages(['section' => 'Unknown HR settings area.']),
        };

        return $prefix;
    }

    private function approvalRules(): array
    {
        return ['enabled' => ['required', 'boolean'], 'supervisors' => ['present', 'array', 'max:100'], 'supervisors.*' => ['required', 'uuid'],
            'steps' => ['required', 'array', 'max:5'], 'steps.*.role' => ['required', 'in:DIRECT_MANAGER,ADMIN,OWNER'], 'requireReason' => ['required', 'boolean']];
    }

    private function defaults(string $section, string $tab): array
    {
        return match ("$section.$tab") {
            'leave.general' => ['yearStartMonth' => 1, 'customMessage' => '', 'notifyEmployee' => false, 'notifyManager' => false, 'sharedCalendar' => 'EVERYONE', 'includeTerminated' => false, 'allowCarryForwardRequest' => false],
            'leave.policies' => ['accrualBasis' => 'full', 'roundingDirection' => 'down', 'roundingUnit' => 0.5, 'minimumNoticeDays' => 0, 'policies' => [['name' => 'Annual', 'entitlementDays' => 8, 'attachmentRequired' => false, 'enabled' => true], ['name' => 'Sick', 'entitlementDays' => 14, 'attachmentRequired' => false, 'enabled' => true]]],
            'payroll.general' => ['signatoryUserId' => '', 'standardHours' => 8, 'showZeroNetPay' => false, 'showSignature' => false, 'hrdfApplicable' => false, 'hrdfPercent' => 1, 'asnbApplicable' => false, 'cyclesPerMonth' => 1],
            'payroll.statutory' => ['lhdnEmployerNumber' => '', 'epfEmployerNumber' => '', 'socsoEmployerCode' => ''],
            'payroll.epf' => ['employerRateMode' => 'standard', 'employerAddOnPercent' => 0, 'voluntaryExcessMethod' => 'table-minimum'],
            'payroll.overtime' => ['normalRate' => 1.5, 'publicHolidayRate' => 2, 'extraRate' => 3, 'customRates' => [], 'workingDaysPerMonth' => 26, 'wagesBasis' => 'salary-allowance', 'rounding' => 'none'],
            'payroll.payslip' => ['format' => 'A4_NO_YTD', 'enableSignature' => false, 'showOvertime' => false, 'showLeaveBalance' => false, 'includePaymentDate' => false, 'includeCutoffPeriod' => false, 'showEpfAddon' => false, 'showHrdf' => true, 'showRemarks' => false, 'includeRecommendationEmail' => true, 'allPayslipsDelivery' => 'email'],
            'claims.general' => ['requireAttachment' => false, 'mileageEnabled' => false, 'mileageCategory' => '', 'mileageRate' => 0, 'limitCutoffDay' => 1, 'categories' => [['name' => 'Travel', 'transactionLimit' => 0, 'monthlyLimit' => 0, 'yearlyLimit' => 0, 'enabled' => true]]],
            'claims.fields' => ['fields' => []],
            'attendance.general' => ['autoApproveClockOut' => false, 'standardHours' => 8, 'weekendDays' => [0, 6], 'timeRoundingMinutes' => 0, 'allowManualEntry' => true],
            'attendance.rules' => ['clockInStart' => '', 'clockInEnd' => '', 'clockOutStart' => '', 'clockOutEnd' => '', 'lateGraceMinutes' => 0, 'requireNoteForManualEntry' => true, 'allowRemoteClockIn' => true],
            default => ['enabled' => true, 'supervisors' => [], 'steps' => [['role' => 'DIRECT_MANAGER'], ['role' => 'ADMIN']], 'requireReason' => false],
        };
    }

    private function supervisors(string $companyId): array
    {
        return DB::table('User as user')->where('user.active', true)->where(function ($query) use ($companyId): void {
            $query->where('user.accountBookId', $companyId)->orWhereIn('user.id', DB::table('AtlasCompanyMembership')->where('accountBookId', $companyId)->where('active', true)->select('userId'));
        })->orderBy('user.name')->get(['user.id', 'user.name', 'user.email'])->map(fn (object $user): array => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email])->all();
    }

    private function validateCompanyUsers(array $validated, string $companyId, string $section, string $tab): void
    {
        $allowedIds = collect($this->supervisors($companyId))->pluck('id')->all();
        $requestedIds = match ("$section.$tab") {
            'payroll.general' => array_filter([$validated['signatoryUserId'] ?? null]),
            'leave.approval', 'claims.approval' => $validated['supervisors'] ?? [],
            default => [],
        };

        if (array_diff($requestedIds, $allowedIds) !== []) {
            throw ValidationException::withMessages(['settings' => 'Select active users from this company only.']);
        }
    }

    private function tabDefinition(string $section, string $tab): array
    {
        abort_unless(isset(self::TABS[$section][$tab]), 404);

        return self::TABS[$section][$tab];
    }

    private function authorizeSettings(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
