<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeImportController extends Controller
{
    private const COLUMNS = ['employeeNo', 'fullName', 'employmentStatus', 'branchCode', 'startDate', 'endDate', 'department', 'jobTitle', 'basicSalary', 'fixedAllowance', 'identityNumber', 'taxNumber', 'epfNumber', 'socsoNumber', 'eisNumber', 'countryCode', 'citizenship', 'dateOfBirth', 'oldIdentityNumber', 'passportNumber'];

    public function index(Request $request): Response
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;

        return Inertia::render('Hr/EmployeeImport', [
            'columns' => self::COLUMNS,
            'branches' => DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderBy('code')->get(['code', 'name', 'isHeadOffice']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $rules = [
            'rows' => ['required', 'array', 'min:1', 'max:500'], 'rows.*.employeeNo' => ['required', 'string', 'max:50'],
            'rows.*.fullName' => ['required', 'string', 'max:160'], 'rows.*.employmentStatus' => ['required', Rule::in(['ACTIVE', 'ON_LEAVE', 'TERMINATED'])],
            'rows.*.branchCode' => ['nullable', 'string', 'max:50'], 'rows.*.startDate' => ['nullable', 'date_format:Y-m-d'],
            'rows.*.endDate' => ['nullable', 'date_format:Y-m-d'], 'rows.*.department' => ['nullable', 'string', 'max:100'],
            'rows.*.jobTitle' => ['nullable', 'string', 'max:120'], 'rows.*.basicSalary' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'rows.*.fixedAllowance' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'rows.*.identityNumber' => ['nullable', 'string', 'max:40'],
            'rows.*.taxNumber' => ['nullable', 'string', 'max:40'], 'rows.*.epfNumber' => ['nullable', 'string', 'max:40'],
            'rows.*.socsoNumber' => ['nullable', 'string', 'max:40'], 'rows.*.eisNumber' => ['nullable', 'string', 'max:40'],
            'rows.*.countryCode' => ['nullable', 'string', 'size:2'], 'rows.*.citizenship' => ['required', 'string', 'size:2'],
            'rows.*.dateOfBirth' => ['nullable', 'date_format:Y-m-d'], 'rows.*.oldIdentityNumber' => ['nullable', 'string', 'max:40'],
            'rows.*.passportNumber' => ['nullable', 'string', 'max:40'],
        ];
        $data = $request->validate($rules);
        $employeeNos = collect($data['rows'])->map(fn ($row) => strtoupper(trim($row['employeeNo'])));
        abort_if($employeeNos->unique()->count() !== $employeeNos->count(), 422, 'The file contains duplicate employee numbers.');
        $existing = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->whereIn('employeeNo', $employeeNos)->pluck('employeeNo')->map(fn ($no) => strtoupper($no));
        abort_if($existing->isNotEmpty(), 422, 'Employee numbers already exist: '.$existing->implode(', '));
        $branches = DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->get(['id', 'code', 'isHeadOffice'])->keyBy(fn ($branch) => strtoupper($branch->code));
        $headOfficeId = $branches->firstWhere('isHeadOffice', true)?->id;
        $now = now();
        $rows = [];
        foreach ($data['rows'] as $index => $row) {
            $branchCode = strtoupper(trim((string) ($row['branchCode'] ?? '')));
            if ($branchCode !== '' && ! $branches->has($branchCode)) {
                throw ValidationException::withMessages(["rows.{$index}.branchCode" => 'Branch code must match an active branch in this company. Leave it blank to assign the employee to HQ.']);
            }
            if ($row['employmentStatus'] === 'TERMINATED' && empty($row['endDate'])) {
                throw ValidationException::withMessages(["rows.{$index}.endDate" => 'An end date is required for terminated employees.']);
            }
            if (! empty($row['endDate']) && empty($row['startDate'])) {
                throw ValidationException::withMessages(["rows.{$index}.startDate" => 'Enter a start date when an end date is provided.']);
            }
            $rows[] = ['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                'employeeNo' => strtoupper(trim($row['employeeNo'])), 'fullName' => trim($row['fullName']),
                'employmentStatus' => $row['employmentStatus'], 'branchId' => $branchCode ? $branches[$branchCode]->id : $headOfficeId,
                'startDate' => $row['startDate'] ?: null, 'endDate' => $row['endDate'] ?: null,
                'department' => trim((string) ($row['department'] ?? '')) ?: null, 'jobTitle' => trim((string) ($row['jobTitle'] ?? '')) ?: null,
                'managerUserId' => null, 'basicSalary' => $row['basicSalary'] ?? null, 'fixedAllowance' => $row['fixedAllowance'] ?? 0,
                'identityNumber' => trim((string) ($row['identityNumber'] ?? '')) ?: null, 'taxNumber' => trim((string) ($row['taxNumber'] ?? '')) ?: null,
                'epfNumber' => trim((string) ($row['epfNumber'] ?? '')) ?: null, 'socsoNumber' => trim((string) ($row['socsoNumber'] ?? '')) ?: null,
                'eisNumber' => trim((string) ($row['eisNumber'] ?? '')) ?: null, 'countryCode' => strtoupper(trim((string) ($row['countryCode'] ?? ''))) ?: null,
                'citizenship' => strtoupper($row['citizenship']), 'dateOfBirth' => $row['dateOfBirth'] ?: null,
                'oldIdentityNumber' => trim((string) ($row['oldIdentityNumber'] ?? '')) ?: null,
                'passportNumber' => trim((string) ($row['passportNumber'] ?? '')) ?: null, 'createdAt' => $now, 'updatedAt' => $now];
        }
        DB::transaction(fn () => DB::table('AtlasEmployee')->insert($rows));

        return redirect()->route('resources.index', ['module' => 'hr', 'resource' => 'employees'])->with('success', count($rows).' employee records imported.');
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
    }
}
