<?php

namespace App\Http\Controllers;

use App\Services\Hr\ClaimWorkflowService;
use App\Support\RecordAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ClaimImportController extends Controller
{
    public function __construct(private ClaimWorkflowService $workflow) {}

    public function store(Request $request): RedirectResponse
    {
        abort_unless(in_array(RecordAccess::workflowRole($request), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        $request->validate(['rows' => ['required', 'array', 'min:1', 'max:500'], 'rows.*' => ['required', 'array']]);
        if (! array_is_list($request->input('rows'))) {
            throw ValidationException::withMessages(['rows' => 'Provide claims as a list of rows.']);
        }

        $companyId = $request->attributes->get('atlas.company')->id;
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('employmentStatus', 'ACTIVE')
            ->get(['id', 'fullName', 'employeeNo'])->keyBy(fn (object $employee): string => mb_strtolower($employee->fullName.' · '.$employee->employeeNo));
        $general = $this->workflow->setting($companyId, 'claims-general');
        $categories = collect($general['categories'] ?? [])->filter(fn (array $category): bool => ($category['enabled'] ?? true) !== false)
            ->pluck('name')->filter()->values()->all();
        $customFields = collect($this->workflow->setting($companyId, 'claims-custom-fields')['fields'] ?? [])
            ->filter(fn (array $field): bool => ($field['enabled'] ?? true) !== false && ! empty($field['name']))->values()->all();
        $errors = [];
        $seen = [];

        DB::transaction(function () use ($request, $companyId, $employees, $categories, $customFields, &$errors, &$seen): void {
            foreach ($request->input('rows') as $index => $row) {
                try {
                    $data = Validator::make($row, [
                        'employee' => ['required', 'string', 'max:250'], 'claimDate' => ['required', 'string'],
                        'category' => ['required', 'string', 'max:100'], 'description' => ['required', 'string', 'max:5000'],
                        'amount' => ['required', 'numeric', 'gt:0', 'max:999999999.99'],
                        'receiptRef' => ['nullable', 'string', 'max:120'], 'distanceKm' => ['nullable', 'numeric', 'gt:0', 'max:999999999.99'],
                        'customValues' => ['nullable', 'array'],
                    ])->validate();
                    $employee = $employees->get(mb_strtolower(trim($data['employee'])));
                    if ($employee === null) {
                        throw ValidationException::withMessages(['employee' => 'Choose an active employee from this company.']);
                    }
                    $category = $categories !== []
                        ? collect($categories)->first(fn (string $name): bool => strcasecmp($name, trim($data['category'])) === 0)
                        : trim($data['category']);
                    if ($category === null) {
                        throw ValidationException::withMessages(['category' => 'Choose an enabled claim category.']);
                    }
                    $claimDate = $this->parseDate($data['claimDate'], 'claimDate');
                    $key = $employee->id."\0".$claimDate."\0".mb_strtolower($category);
                    if (isset($seen[$key])) {
                        throw ValidationException::withMessages(['claimDate' => 'Duplicate claim: matches record '.($seen[$key] + 1).'.']);
                    }
                    $seen[$key] = $index;
                    if (DB::table('AtlasHrClaim')->where('accountBookId', $companyId)->where('employeeId', $employee->id)
                        ->where('claimDate', $claimDate)->whereRaw('LOWER("category") = ?', [mb_strtolower($category)])->exists()) {
                        throw ValidationException::withMessages(['claimDate' => 'This employee already has this category on this date.']);
                    }
                    $values = [];
                    foreach ($customFields as $field) {
                        $name = $field['name'];
                        $value = trim((string) (($data['customValues'] ?? [])[$name] ?? ''));
                        if ($value !== '' && ($field['type'] ?? '') === 'date') {
                            $value = $this->parseDate($value, 'customValues.'.$name);
                        }
                        $values[$name] = $value;
                    }
                    $this->workflow->save($companyId, $request->user()->id, RecordAccess::workflowRole($request), [
                        'employeeId' => $employee->id, 'claimDate' => $claimDate, 'category' => $category,
                        'description' => $data['description'], 'amount' => $data['amount'],
                        'receiptRef' => $data['receiptRef'] ?? null, 'distanceKm' => $data['distanceKm'] ?? null,
                        'customValues' => $values,
                    ]);
                } catch (ValidationException $exception) {
                    foreach ($exception->errors() as $field => $messages) {
                        $column = $field === 'attachment' ? 'category' : $field;
                        foreach ($messages as $message) {
                            $errors["rows.{$index}.{$column}"][] = 'Row '.($index + 1).': '.($field === 'attachment' ? $message.' Submit using the claim form with the receipt.' : $message);
                        }
                    }
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        });

        return redirect()->route('resources.index', ['module' => 'hr', 'resource' => 'claims'])
            ->with('success', count($request->input('rows')).' claims imported.');
    }

    private function parseDate(string $value, string $field): string
    {
        if (! preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', trim($value), $parts)
            || ! checkdate((int) ($parts[2] ?? 0), (int) ($parts[1] ?? 0), (int) ($parts[3] ?? 0))) {
            throw ValidationException::withMessages([$field => 'Enter a valid date in DD/MM/YYYY format.']);
        }

        return CarbonImmutable::createFromDate((int) $parts[3], (int) $parts[2], (int) $parts[1], 'UTC')->format('Y-m-d');
    }
}
