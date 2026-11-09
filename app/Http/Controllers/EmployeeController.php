<?php

namespace App\Http\Controllers;

use App\Services\Auth\AgencyAccess;
use App\Services\Auth\UserIdentityProtection;
use App\Services\Hr\EmployeeAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class EmployeeController extends Controller
{
    public function create(Request $request): InertiaResponse
    {
        $this->authorizeManage($request);

        return $this->form($request);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $id)
            ->select('AtlasEmployee.*')->selectSub(
                DB::table('User')->select('name')->whereColumn('User.id', 'AtlasEmployee.created_by_id'), 'createdBy',
            )->firstOrFail();

        return $this->form($request, $employee);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $this->validated($request, $companyId);
        DB::transaction(function () use ($data, $request, $companyId): void {
            $identities = app(UserIdentityProtection::class);
            $identities->lockCompany($companyId);
            $identities->lockUsers([$data['userId'] ?? null, $data['managerUserId'] ?? null, (string) $request->user()->id]);
            DB::table('AtlasEmployee')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                ...$data, 'created_by_id' => $request->user()->id, 'created_at' => now()->toDateString(), 'createdAt' => now(), 'updatedAt' => now()]);
            if ($data['employmentStatus'] === 'TERMINATED') {
                app(EmployeeAccessService::class)->disable($companyId, $data['userId'] ?? null);
            }
        });

        return redirect()->route('resources.index', ['module' => 'hr', 'resource' => 'employees'])->with('success', 'Employee added.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $id)->firstOrFail();
        $data = $this->validated($request, $companyId, $id);
        if ($employee->employmentStatus === 'TERMINATED' && $data['employmentStatus'] !== 'TERMINATED') {
            throw ValidationException::withMessages(['employmentStatus' => 'Terminated employee records are retained for payroll audit and cannot be reactivated here.']);
        }
        DB::transaction(function () use ($data, $companyId, $id, $request): void {
            $identities = app(UserIdentityProtection::class);
            $identities->lockCompany($companyId);
            $current = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $id)->firstOrFail();
            $identities->lockUsers([$current->userId, $data['userId'] ?? null, $data['managerUserId'] ?? null]);
            $record = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($record->employmentStatus === 'TERMINATED' && $data['employmentStatus'] !== 'TERMINATED') {
                throw ValidationException::withMessages(['employmentStatus' => 'Inactive employees cannot be reactivated here.']);
            }
            if ($data['employmentStatus'] === 'TERMINATED') {
                if (in_array($request->user()->id, array_filter([$record->userId, $data['userId'] ?? null]), true)) {
                    throw ValidationException::withMessages(['employmentStatus' => 'You cannot disable your own login.']);
                }
                app(EmployeeAccessService::class)->disable($companyId, $record->userId);
                app(EmployeeAccessService::class)->disable($companyId, $data['userId'] ?? null);
            }
            DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $id)
                ->update([...$data, 'updatedAt' => now()]);
        });

        return redirect()->route('resources.index', ['module' => 'hr', 'resource' => 'employees'])->with('success', 'Employee updated.');
    }

    public function terminate(Request $request, string $id): RedirectResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($request, $companyId, $id): void {
            $identities = app(UserIdentityProtection::class);
            $identities->lockCompany($companyId);
            $current = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $id)->firstOrFail();
            $identities->lockUsers([$current->userId]);
            $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($employee->userId === $request->user()->id) {
                throw ValidationException::withMessages(['employee' => 'You cannot terminate the employee linked to your own login.']);
            }
            DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $id)->update([
                'employmentStatus' => 'TERMINATED', 'endDate' => $employee->endDate ?? max($employee->startDate ?? '', now()->toDateString()), 'updatedAt' => now(),
            ]);
            app(EmployeeAccessService::class)->disable($companyId, $employee->userId);
        });

        return redirect()->route('resources.index', ['module' => 'hr', 'resource' => 'employees'])
            ->with('success', 'Employee is inactive. Their linked login has been disabled.');
    }

    private function form(Request $request, ?object $employee = null): InertiaResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;

        return Inertia::render('Hr/EmployeeForm', [
            'employee' => $employee,
            'branches' => DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)
                ->orderByDesc('isHeadOffice')->orderBy('name')->get(['id', 'code', 'name', 'isHeadOffice']),
            'managers' => app(AgencyAccess::class)->users($companyId)->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'userAccounts' => DB::table('User')->whereIn('id', app(AgencyAccess::class)->userIds($companyId, false))
                ->where(fn ($query) => $query->whereIn('id', app(AgencyAccess::class)->users($companyId)->select('id'))->orWhere('id', $employee?->userId))
                ->where(function ($query) use ($companyId, $employee): void {
                    $query->whereNotIn('id', DB::table('AtlasEmployee')->where('accountBookId', $companyId)
                        ->when($employee, fn ($query) => $query->where('id', '<>', $employee->id))
                        ->whereNotNull('userId')->select('userId'));
                    if ($employee?->userId) {
                        $query->orWhere('id', $employee->userId);
                    }
                })->orderBy('name')->get(['id', 'name']),
        ]);
    }

    private function validated(Request $request, string $companyId, ?string $id = null): array
    {
        $request->merge([
            'employeeNo' => mb_strtoupper(trim((string) $request->input('employeeNo'))),
            'email' => mb_strtolower(trim((string) $request->input('email'))),
        ]);
        $data = $request->validate([
            'employeeNo' => ['required', 'string', 'max:50', Rule::unique('AtlasEmployee', 'employeeNo')->where('accountBookId', $companyId)->ignore($id)],
            'fullName' => ['required', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:255'],
            'employmentStatus' => ['required', Rule::in(['ACTIVE', 'ON_LEAVE', 'TERMINATED'])],
            'branchId' => ['nullable', 'uuid', Rule::exists('AtlasBranch', 'id')->where('accountBookId', $companyId)->where('active', true)],
            'startDate' => ['nullable', 'date_format:d/m/Y'], 'endDate' => ['nullable', 'date_format:d/m/Y'],
            'department' => ['nullable', 'string', 'max:100'], 'jobTitle' => ['nullable', 'string', 'max:120'],
            'managerUserId' => ['nullable', 'uuid', Rule::exists('User', 'id')->where(fn ($query) => $query->whereIn('id', app(AgencyAccess::class)->userIds($companyId)))->where('active', true)],
            'userId' => ['nullable', 'uuid', Rule::exists('User', 'id')->where(fn ($query) => $query->whereIn('id', app(AgencyAccess::class)->userIds($companyId, false)))
                ->where(fn ($query) => $query->whereIn('id', app(AgencyAccess::class)->users($companyId)->select('id'))
                    ->orWhere('id', $id ? DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $id)->value('userId') : null)), Rule::unique('AtlasEmployee', 'userId')->where('accountBookId', $companyId)->ignore($id)],
            'basicSalary' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'fixedAllowance' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'identityNumber' => ['nullable', 'string', 'max:40'], 'taxNumber' => ['nullable', 'string', 'max:40'],
            'epfNumber' => ['nullable', 'string', 'max:40'], 'socsoNumber' => ['nullable', 'string', 'max:40'],
            'eisNumber' => ['nullable', 'string', 'max:40'], 'countryCode' => ['nullable', 'string', 'size:2'],
            'citizenship' => ['required', 'string', 'size:2'], 'dateOfBirth' => ['nullable', 'date_format:d/m/Y'],
            'oldIdentityNumber' => ['nullable', 'string', 'max:40'], 'passportNumber' => ['nullable', 'string', 'max:40'],
        ]);
        $duplicateErrors = [];
        foreach (['employeeNo' => 'Employee code', 'email' => 'Email address'] as $field => $label) {
            if (DB::table('AtlasEmployee')->where('accountBookId', $companyId)
                ->when($id !== null, fn ($query) => $query->where('id', '<>', $id))
                ->whereRaw('LOWER(TRIM("'.$field.'")) = ?', [mb_strtolower($data[$field])])->exists()) {
                $duplicateErrors[$field] = $label.' already exists for another employee in your company.';
            }
        }
        if ($duplicateErrors !== []) {
            throw ValidationException::withMessages($duplicateErrors);
        }
        if ($data['employmentStatus'] === 'TERMINATED' && empty($data['endDate'])) {
            $data['endDate'] = now()->format('d/m/Y');
        }
        if ($data['employmentStatus'] === 'TERMINATED' && ($data['userId'] ?? null) === $request->user()->id) {
            throw ValidationException::withMessages(['employmentStatus' => 'You cannot disable your own login.']);
        }
        if (trim($data['fullName']) === '') {
            throw ValidationException::withMessages(['fullName' => 'Enter the employee name.']);
        }
        $startDate = $this->normaliseDate($data['startDate'] ?? null);
        $endDate = $this->normaliseDate($data['endDate'] ?? null);
        if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
            throw ValidationException::withMessages(['endDate' => 'End date must be on or after start date.']);
        }
        $headOfficeId = DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)
            ->where('isHeadOffice', true)->value('id');

        return [
            ...$data,
            'employeeNo' => strtoupper(trim($data['employeeNo'])), 'fullName' => trim($data['fullName']),
            'startDate' => $startDate, 'endDate' => $endDate,
            'department' => isset($data['department']) ? trim($data['department']) : null,
            'jobTitle' => isset($data['jobTitle']) ? trim($data['jobTitle']) : null,
            'basicSalary' => $data['basicSalary'] ?? null, 'fixedAllowance' => $data['fixedAllowance'] ?? 0,
            'dateOfBirth' => $this->normaliseDate($data['dateOfBirth'] ?? null),
            'identityNumber' => trim($data['identityNumber'] ?? '') ?: null,
            'taxNumber' => trim($data['taxNumber'] ?? '') ?: null,
            'epfNumber' => trim($data['epfNumber'] ?? '') ?: null,
            'socsoNumber' => trim($data['socsoNumber'] ?? '') ?: null,
            'eisNumber' => trim($data['eisNumber'] ?? '') ?: null,
            'countryCode' => strtoupper(trim($data['countryCode'] ?? '')) ?: null,
            'citizenship' => strtoupper($data['citizenship']),
            'oldIdentityNumber' => trim($data['oldIdentityNumber'] ?? '') ?: null,
            'passportNumber' => trim($data['passportNumber'] ?? '') ?: null,
            'branchId' => $data['branchId'] ?: $headOfficeId,
        ];
    }

    private function normaliseDate(?string $date): ?string
    {
        return $date === null || $date === '' ? null : CarbonImmutable::createFromFormat('!d/m/Y', $date)->format('Y-m-d');
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
    }
}
