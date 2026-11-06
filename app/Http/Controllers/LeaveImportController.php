<?php

namespace App\Http\Controllers;

use App\Services\Hr\LeaveWorkflowService;
use App\Support\RecordAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class LeaveImportController extends Controller
{
    public function __construct(private LeaveWorkflowService $leaveWorkflow) {}

    public function store(Request $request): RedirectResponse
    {
        abort_unless(in_array(RecordAccess::workflowRole($request), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        $request->validate(['rows' => ['required', 'array', 'min:1', 'max:500'], 'rows.*' => ['required', 'array']]);
        if (! array_is_list($request->input('rows'))) {
            throw ValidationException::withMessages(['rows' => 'Provide leave requests as a list of rows.']);
        }

        $companyId = $request->attributes->get('atlas.company')->id;
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('employmentStatus', 'ACTIVE')
            ->get(['id', 'fullName', 'employeeNo'])->keyBy(fn (object $employee): string => mb_strtolower($employee->fullName.' · '.$employee->employeeNo));
        $settings = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', 'leave-policies')->value('data');
        $policySettings = is_string($settings) ? (json_decode($settings, true) ?: []) : (is_array($settings) ? $settings : []);
        $policies = $policySettings['policies'] ?? [];
        $policiesConfigured = array_key_exists('policies', $policySettings);
        $enabledTypes = collect($policies)->filter(fn (array $policy): bool => ($policy['enabled'] ?? true) !== false)
            ->pluck('name')->filter()->values()->all();
        $errors = [];
        $seen = [];

        DB::transaction(function () use ($request, $companyId, $employees, $enabledTypes, $policiesConfigured, &$errors, &$seen): void {
            foreach ($request->input('rows') as $index => $row) {
                try {
                    $data = Validator::make($row, [
                        'employee' => ['required', 'string', 'max:250'],
                        'leaveType' => ['required', 'string', 'max:100'],
                        'startDate' => ['required', 'string'],
                        'endDate' => ['required', 'string'],
                        'reason' => ['nullable', 'string', 'max:5000'],
                    ])->validate();
                    $employee = $employees->get(mb_strtolower(trim($data['employee'])));
                    if ($employee === null) {
                        throw ValidationException::withMessages(['employee' => 'Choose an active employee from this company.']);
                    }
                    $leaveType = $policiesConfigured
                        ? collect($enabledTypes)->first(fn (string $type): bool => strcasecmp($type, trim($data['leaveType'])) === 0)
                        : trim($data['leaveType']);
                    if ($leaveType === null) {
                        throw ValidationException::withMessages(['leaveType' => 'Choose an enabled leave type.']);
                    }
                    $startDate = $this->parseDate($data['startDate'], 'startDate');
                    $endDate = $this->parseDate($data['endDate'], 'endDate');
                    if ($endDate < $startDate) {
                        throw ValidationException::withMessages(['endDate' => 'End date must be on or after start date.']);
                    }
                    $key = $employee->id."\0".mb_strtolower($leaveType)."\0".$startDate."\0".$endDate;
                    if (isset($seen[$key])) {
                        throw ValidationException::withMessages(['startDate' => 'Duplicate leave request: matches record '.($seen[$key] + 1).'.']);
                    }
                    $seen[$key] = $index;
                    if (DB::table('AtlasHrLeaveRequest')->where('accountBookId', $companyId)->where('employeeId', $employee->id)
                        ->whereRaw('LOWER("leaveType") = ?', [mb_strtolower($leaveType)])
                        ->where('startDate', $startDate)->where('endDate', $endDate)->exists()) {
                        throw ValidationException::withMessages(['startDate' => 'This employee already has this leave type for these dates.']);
                    }
                    $this->leaveWorkflow->submit($companyId, $request->user()->id, RecordAccess::workflowRole($request), [
                        'employeeId' => $employee->id, 'leaveType' => $leaveType,
                        'startDate' => $startDate, 'endDate' => $endDate, 'reason' => $data['reason'] ?? null,
                    ]);
                } catch (ValidationException $exception) {
                    foreach ($exception->errors() as $field => $messages) {
                        $column = $field === 'attachment' ? 'leaveType' : $field;
                        $errors["rows.{$index}.{$column}"] = array_map(
                            fn (string $message): string => 'Row '.($index + 1).': '.($field === 'attachment' ? $message.' Apply using the leave form with the document.' : $message),
                            $messages,
                        );
                    }
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        });

        return redirect()->route('resources.index', ['module' => 'hr', 'resource' => 'leave'])
            ->with('success', count($request->input('rows')).' leave requests imported.');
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
