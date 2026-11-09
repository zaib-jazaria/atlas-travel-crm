<?php

namespace App\Http\Controllers;

use App\Services\Auth\AgencyAccess;
use App\Services\Auth\UserIdentityProtection;
use App\Services\Hr\EmployeeAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeImportController extends Controller
{
    public function index(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);

        return redirect()->route('resources.index', ['module' => 'hr', 'resource' => 'employees']);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $inputRows = $request->input('rows', []);
        if (is_array($inputRows)) {
            foreach ($inputRows as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $status = mb_strtolower(trim((string) ($row['employmentStatus'] ?? '')));
                $inputRows[$index]['employmentStatus'] = ['active' => 'ACTIVE', 'on leave' => 'ON_LEAVE', 'terminated' => 'TERMINATED', 'inactive' => 'TERMINATED'][$status] ?? ($row['employmentStatus'] ?? null);
            }
            $request->merge(['rows' => $inputRows]);
        }
        $rules = [
            'rows' => ['required', 'array', 'min:1', 'max:500'], 'rows.*.employeeNo' => ['required', 'string', 'max:50'],
            'rows.*.email' => ['required', 'email', 'max:255'],
            'rows.*.fullName' => ['required', 'string', 'max:160'], 'rows.*.employmentStatus' => ['required', Rule::in(['ACTIVE', 'ON_LEAVE', 'TERMINATED'])],
            'rows.*.branchCode' => ['nullable', 'string', 'max:160'], 'rows.*.managerName' => ['nullable', 'string', 'max:160'],
            'rows.*.userName' => ['nullable', 'string', 'max:160'], 'rows.*.startDate' => ['nullable', 'date_format:d/m/Y,Y-m-d'],
            'rows.*.endDate' => ['nullable', 'date_format:d/m/Y,Y-m-d'], 'rows.*.department' => ['nullable', 'string', 'max:100'],
            'rows.*.jobTitle' => ['nullable', 'string', 'max:120'], 'rows.*.basicSalary' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'rows.*.fixedAllowance' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'rows.*.identityNumber' => ['nullable', 'string', 'max:40'],
            'rows.*.taxNumber' => ['nullable', 'string', 'max:40'], 'rows.*.epfNumber' => ['nullable', 'string', 'max:40'],
            'rows.*.socsoNumber' => ['nullable', 'string', 'max:40'], 'rows.*.eisNumber' => ['nullable', 'string', 'max:40'],
            'rows.*.countryCode' => ['nullable', 'string', 'size:2'], 'rows.*.citizenship' => ['required', 'string', 'size:2'],
            'rows.*.dateOfBirth' => ['nullable', 'date_format:d/m/Y,Y-m-d'], 'rows.*.oldIdentityNumber' => ['nullable', 'string', 'max:40'],
            'rows.*.passportNumber' => ['nullable', 'string', 'max:40'],
        ];
        $data = $request->validate($rules);
        $uniqueNumbers = ['email' => 'Email address', 'passportNumber' => 'Passport number', 'identityNumber' => 'Identity number', 'taxNumber' => 'Tax number'];
        $existingEmployees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->get(['employeeNo', ...array_keys($uniqueNumbers)]);
        $existingEmployeeNos = $existingEmployees->pluck('employeeNo')->filter()
            ->map(fn (string $number): string => mb_strtoupper(trim($number)))->all();
        $existingNumbers = [];
        foreach ($uniqueNumbers as $field => $label) {
            $existingNumbers[$field] = $existingEmployees->pluck($field)->filter()
                ->map(fn (string $number): string => mb_strtoupper(trim($number)))->filter()->all();
        }
        $branchRows = DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->get(['id', 'code', 'name', 'isHeadOffice']);
        $branches = $branchRows->keyBy(fn ($branch) => strtoupper($branch->code));
        $headOfficeId = $branches->firstWhere('isHeadOffice', true)?->id;
        $users = app(AgencyAccess::class)->users($companyId)->where('active', true)->get(['id', 'name']);
        $linkedUserIds = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->whereNotNull('userId')->pluck('userId')->all();
        $now = now();
        $rows = [];
        $errors = [];
        $seenEmployeeNos = [];
        $seenNumbers = [];
        $seenUserIds = [];
        foreach ($data['rows'] as $index => $row) {
            $startDate = $this->normaliseDate($row['startDate'] ?? null);
            $endDate = $this->normaliseDate($row['endDate'] ?? null);
            $dateOfBirth = $this->normaliseDate($row['dateOfBirth'] ?? null);
            $branchValue = trim((string) ($row['branchCode'] ?? ''));
            if (mb_strtolower($branchValue) === 'head office / no branch') {
                $branchValue = '';
            }
            $branchMatches = $branchRows->filter(fn (object $branch): bool => mb_strtolower($branch->name) === mb_strtolower($branchValue)
                || mb_strtolower($branch->code.' · '.$branch->name) === mb_strtolower($branchValue)
                || mb_strtolower($branch->code.' · '.$branch->name.($branch->isHeadOffice ? ' (HQ)' : '')) === mb_strtolower($branchValue));
            $branchCode = strtoupper($branchMatches->count() === 1 ? $branchMatches->first()->code : $branchValue);
            $employeeNo = mb_strtoupper(trim($row['employeeNo']));
            if (isset($seenEmployeeNos[$employeeNo])) {
                $errors["rows.{$index}.employeeNo"] = 'Employee ID is repeated in record '.($seenEmployeeNos[$employeeNo] + 1).'.';
            }
            $seenEmployeeNos[$employeeNo] ??= $index;
            if (in_array($employeeNo, $existingEmployeeNos, true)) {
                $errors["rows.{$index}.employeeNo"] = 'This employee ID already exists in your company.';
            }
            foreach ($uniqueNumbers as $field => $label) {
                $number = mb_strtoupper(trim((string) ($row[$field] ?? '')));
                if ($number === '') {
                    continue;
                }
                if (isset($seenNumbers[$field][$number])) {
                    $errors["rows.{$index}.{$field}"] = $label.' is repeated in record '.($seenNumbers[$field][$number] + 1).'.';
                }
                $seenNumbers[$field][$number] ??= $index;
                if (in_array($number, $existingNumbers[$field], true)) {
                    $errors["rows.{$index}.{$field}"] = 'This '.lcfirst($label).' already exists in your company.';
                }
            }
            if ($branchMatches->count() > 1 || ($branchCode !== '' && ! $branches->has($branchCode))) {
                $errors["rows.{$index}.branchCode"] = 'Enter an active branch name or code in this company, or leave it blank for HQ.';
            }
            if ($row['employmentStatus'] === 'TERMINATED' && $endDate === null) {
                $errors["rows.{$index}.endDate"] = 'An end date is required for terminated employees.';
            }
            if ($endDate !== null && $startDate === null) {
                $errors["rows.{$index}.startDate"] = 'Enter a start date when an end date is provided.';
            }
            if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
                $errors["rows.{$index}.endDate"] = 'End date must be on or after start date.';
            }
            $managerId = $this->resolveUser($users, $row['managerName'] ?? null, "rows.{$index}.managerName", $errors);
            $userId = $this->resolveUser($users, $row['userName'] ?? null, "rows.{$index}.userName", $errors);
            if ($userId !== null && in_array($userId, $linkedUserIds, true)) {
                $errors["rows.{$index}.userName"] = 'This MyAtlas login is already linked to an employee.';
            }
            if ($userId !== null && isset($seenUserIds[$userId])) {
                $errors["rows.{$index}.userName"] = 'This MyAtlas login is repeated in record '.($seenUserIds[$userId] + 1).'.';
            }
            if ($userId !== null) {
                $seenUserIds[$userId] ??= $index;
            }
            $rows[] = ['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                'employeeNo' => $employeeNo, 'fullName' => trim($row['fullName']), 'email' => mb_strtolower(trim($row['email'])),
                'employmentStatus' => $row['employmentStatus'], 'branchId' => $branches->get($branchCode)?->id ?? $headOfficeId,
                'startDate' => $startDate, 'endDate' => $endDate,
                'department' => trim((string) ($row['department'] ?? '')) ?: null, 'jobTitle' => trim((string) ($row['jobTitle'] ?? '')) ?: null,
                'managerUserId' => $managerId, 'userId' => $userId, 'basicSalary' => $row['basicSalary'] ?? null, 'fixedAllowance' => $row['fixedAllowance'] ?? 0,
                'identityNumber' => trim((string) ($row['identityNumber'] ?? '')) ?: null, 'taxNumber' => trim((string) ($row['taxNumber'] ?? '')) ?: null,
                'epfNumber' => trim((string) ($row['epfNumber'] ?? '')) ?: null, 'socsoNumber' => trim((string) ($row['socsoNumber'] ?? '')) ?: null,
                'eisNumber' => trim((string) ($row['eisNumber'] ?? '')) ?: null, 'countryCode' => strtoupper(trim((string) ($row['countryCode'] ?? ''))) ?: null,
                'citizenship' => strtoupper($row['citizenship']), 'dateOfBirth' => $dateOfBirth,
                'oldIdentityNumber' => trim((string) ($row['oldIdentityNumber'] ?? '')) ?: null,
                'passportNumber' => trim((string) ($row['passportNumber'] ?? '')) ?: null, 'created_by_id' => $request->user()->id, 'created_at' => $now->toDateString(), 'createdAt' => $now, 'updatedAt' => $now];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        DB::transaction(function () use ($rows, $request, $companyId): void {
            $identities = app(UserIdentityProtection::class);
            $identities->lockCompany($companyId);
            $userIds = [(string) $request->user()->id];
            foreach ($rows as $row) {
                $userIds[] = $row['userId'];
                $userIds[] = $row['managerUserId'];
            }
            $identities->lockUsers($userIds);
            DB::table('AtlasEmployee')->insert($rows);
            foreach ($rows as $row) {
                if ($row['employmentStatus'] === 'TERMINATED') {
                    if ($row['userId'] === $request->user()->id) {
                        throw ValidationException::withMessages(['rows' => 'You cannot disable your own login.']);
                    }
                    app(EmployeeAccessService::class)->disable($companyId, $row['userId']);
                }
            }
        });

        return redirect()->route('resources.index', ['module' => 'hr', 'resource' => 'employees'])->with('success', count($rows).' employee records imported.');
    }

    private function normaliseDate(?string $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        return str_contains($date, '/') ? CarbonImmutable::createFromFormat('!d/m/Y', $date)->format('Y-m-d') : $date;
    }

    private function resolveUser(Collection $users, ?string $name, string $field, array &$errors): ?string
    {
        $name = trim((string) $name);
        if ($name === '' || in_array(mb_strtolower($name), ['no manager selected', 'no login linked'], true)) {
            return null;
        }
        $matches = $users->filter(fn (object $user): bool => mb_strtolower($user->name) === mb_strtolower($name));
        if ($matches->count() !== 1) {
            $errors[$field] = $matches->isEmpty() ? 'Choose an active MyAtlas user in this company.' : 'Multiple users have this name. Please ask an administrator to distinguish them.';

            return null;
        }

        return $matches->first()->id;
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
    }
}
