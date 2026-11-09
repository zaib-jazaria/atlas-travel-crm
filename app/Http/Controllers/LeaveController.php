<?php

namespace App\Http\Controllers;

use App\Services\Hr\LeaveWorkflowService;
use App\Support\RecordAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class LeaveController extends Controller
{
    public function __construct(private LeaveWorkflowService $leaveWorkflow) {}

    public function create(Request $request): InertiaResponse
    {
        return $this->form($request);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        return $this->form($request, $this->requestRow($request, $id, true));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'employeeId' => ['required', 'uuid'], 'leaveType' => ['required', 'string', 'max:100'],
            'startDate' => ['required', 'date_format:Y-m-d'], 'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'reason' => ['nullable', 'string', 'max:5000'], 'attachment' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:3072'],
        ]);
        $file = $request->file('attachment');
        $attachment = $file ? ['name' => $file->getClientOriginalName(), 'mime' => $file->getMimeType(),
            'data' => file_get_contents($file->getRealPath())] : null;
        $this->leaveWorkflow->submit($request->attributes->get('atlas.company')->id, $request->user()->id,
            RecordAccess::workflowRole($request), $data, $attachment);

        return $this->backToList()->with('success', 'Leave request submitted.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->save($request, $this->requestRow($request, $id));

        return $this->backToList()->with('success', 'Leave request updated.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $row = $this->requestRow($request, $id);
        abort_unless($row->userId === $request->user()->id, 403, 'Only the employee who submitted this request can remove it.');
        if (! in_array($row->status, ['PENDING', 'RETURNED'], true) || $row->approvalStep > 0) {
            throw ValidationException::withMessages(['leave' => 'Only an unreviewed or returned request can be removed.']);
        }
        DB::table('AtlasHrLeaveRequest')->where('accountBookId', $row->accountBookId)->where('id', $id)->delete();

        return $this->backToList()->with('success', 'Leave request removed.');
    }

    public function decide(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:APPROVED,REJECTED,RETURNED'], 'reason' => ['nullable', 'string', 'max:5000']]);
        $this->leaveWorkflow->decide($request->attributes->get('atlas.company')->id, $request->user()->id,
            RecordAccess::workflowRole($request), $id, $data['decision'], $data['reason'] ?? null);

        return $this->backToList()->with('success', 'Leave decision saved.');
    }

    public function attachment(Request $request, string $id): BinaryFileResponse
    {
        $row = $this->requestRow($request, $id, true);
        abort_unless($row->attachmentName && $row->attachmentMime && $row->attachmentData, 404);
        $path = tempnam(sys_get_temp_dir(), 'atlas-leave-');
        file_put_contents($path, is_resource($row->attachmentData) ? stream_get_contents($row->attachmentData) : $row->attachmentData);

        return response()->download($path, $row->attachmentName, ['Content-Type' => $row->attachmentMime])->deleteFileAfterSend(true);
    }

    private function form(Request $request, ?object $row = null): InertiaResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('employmentStatus', 'ACTIVE');
        $employeeLocked = ! $this->manager($request);
        if ($employeeLocked) {
            $employees->where('userId', $request->user()->id);
        }
        $policies = $this->setting($companyId, 'leave-policies');
        $employee = $row ? DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $row->employeeId)->first(['id', 'fullName', 'employeeNo', 'userId', 'managerUserId']) : null;
        $roles = $this->approvalRoles($this->setting($companyId, 'leave-approval'));
        $requiredRole = $row ? ($roles[$row->approvalStep] ?? 'ADMIN') : null;
        $role = RecordAccess::workflowRole($request);
        $canDecide = $row && $row->status === 'PENDING' && $employee && $employee->userId !== $request->user()->id && (in_array($role, ['OWNER', 'ADMIN'], true) || match ($requiredRole) {
            'DIRECT_MANAGER' => $employee->managerUserId === $request->user()->id,
            'OWNER' => $role === 'OWNER',
            default => in_array($role, ['OWNER', 'ADMIN'], true),
        });

        return Inertia::render('Hr/LeaveForm', [
            'leave' => $row ? collect($row)->except(['attachmentData', 'attachmentMime'])->all() : null,
            'employees' => $employeeLocked && $employee
                ? [collect($employee)->only(['id', 'fullName', 'employeeNo'])->all()]
                : $employees->orderBy('fullName')->orderBy('id')->get(['id', 'fullName', 'employeeNo']),
            'employeeLocked' => $employeeLocked,
            'policies' => collect($policies['policies'] ?? [])->filter(fn ($policy) => ($policy['enabled'] ?? true) !== false)->pluck('name')->values(),
            'canDecide' => (bool) $canDecide,
            'requiresDecisionReason' => (bool) ($this->setting($companyId, 'leave-approval')['requireReason'] ?? false),
            'canEdit' => ! $row || (in_array('hr.leave.manage', $request->attributes->get('atlas.permissions', ['hr.leave.manage']), true) && $row->status === 'PENDING' && (int) $row->approvalStep === 0
                && ($this->manager($request) || $employee?->userId === $request->user()->id)),
            'canDelete' => $row && $employee?->userId === $request->user()->id,
        ]);
    }

    private function save(Request $request, ?object $existing = null): void
    {
        $data = $request->validate([
            'employeeId' => ['required', 'uuid'], 'leaveType' => ['required', 'string', 'max:100'],
            'startDate' => ['required', 'date_format:Y-m-d'], 'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'reason' => ['nullable', 'string', 'max:5000'], 'attachment' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:3072'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($request, $existing, $data, $companyId): void {
            $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $data['employeeId'])->lockForUpdate()->first();
            abort_unless($employee, 404);
            abort_unless($employee->employmentStatus === 'ACTIVE', 422, 'Choose an active employee.');
            abort_if(! $this->manager($request) && $employee->userId !== $request->user()->id, 403);
            if ($existing && ($existing->status !== 'PENDING' || $existing->approvalStep > 0)) {
                throw ValidationException::withMessages(['leave' => 'Only a pending request awaiting review can be edited.']);
            }
            $start = CarbonImmutable::parse($data['startDate'], 'UTC');
            $end = CarbonImmutable::parse($data['endDate'], 'UTC');
            if ($start->diffInDays($end) >= 366) {
                throw ValidationException::withMessages(['endDate' => 'A leave request cannot exceed one year.']);
            }
            $approval = $this->setting($companyId, 'leave-approval');
            $policies = $this->setting($companyId, 'leave-policies');
            $general = $this->setting($companyId, 'leave-general');
            if (($approval['requireReason'] ?? false) && ! trim($data['reason'] ?? '')) {
                throw ValidationException::withMessages(['reason' => 'A reason is required by the leave settings.']);
            }
            $configured = $policies['policies'] ?? null;
            $policy = collect(is_array($configured) ? $configured : [])->first(fn ($item) => strcasecmp((string) ($item['name'] ?? ''), $data['leaveType']) === 0);
            if (is_array($configured) && (! $policy || ($policy['enabled'] ?? true) === false)) {
                throw ValidationException::withMessages(['leaveType' => 'Choose an enabled leave policy.']);
            }
            if (($policy['attachmentRequired'] ?? false) && ! $request->hasFile('attachment') && ! $existing?->attachmentName) {
                throw ValidationException::withMessages(['attachment' => 'This leave policy requires an attachment.']);
            }
            $notice = max(0, (int) ($policies['minimumNoticeDays'] ?? 0));
            if ($notice && strcasecmp($data['leaveType'], 'emergency') !== 0 && CarbonImmutable::now('UTC')->startOfDay()->diffInDays($start, false) < $notice) {
                throw ValidationException::withMessages(['startDate' => "Apply at least {$notice} days before leave starts."]);
            }
            $this->leaveWorkflow->assertNoOverlap($companyId, $employee->id, $data['startDate'], $data['endDate'], $existing?->id);
            $this->checkEntitlement($companyId, $employee, $data, $existing, $policy, $policies, $general, $start, $end);
            $now = now();
            $values = ['employeeId' => $employee->id, 'leaveType' => trim($data['leaveType']), 'startDate' => $data['startDate'],
                'endDate' => $data['endDate'], 'reason' => trim($data['reason'] ?? '') ?: null, 'updatedAt' => $now];
            if ($request->hasFile('attachment')) {
                $file = $request->file('attachment');
                $values['attachmentName'] = substr(preg_replace('/[^A-Za-z0-9._-]/', '_', $file->getClientOriginalName()), 0, 120);
                $values['attachmentMime'] = $file->getMimeType();
                $values['attachmentData'] = file_get_contents($file->getRealPath());
            }
            if ($existing) {
                DB::table('AtlasHrLeaveRequest')->where('accountBookId', $companyId)->where('id', $existing->id)->update($values);
            } else {
                DB::table('AtlasHrLeaveRequest')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                    ...$values, 'status' => count($this->approvalRoles($approval)) ? 'PENDING' : 'APPROVED',
                    'approvalStep' => 0, 'created_by_id' => $request->user()->id, 'created_at' => $now->toDateString(), 'createdAt' => $now]);
            }
        });
    }

    private function checkEntitlement(string $companyId, object $employee, array $data, ?object $existing, ?array $policy, array $policies, array $general, CarbonImmutable $start, CarbonImmutable $end): void
    {
        if (! $policy || (float) ($policy['entitlementDays'] ?? 0) <= 0) {
            return;
        }
        $month = min(12, max(1, (int) ($general['yearStartMonth'] ?? 1)));
        $year = $start->month >= $month ? $start->year : $start->year - 1;
        $yearStart = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'UTC');
        $yearEnd = $yearStart->addYear();
        $prior = DB::table('AtlasHrLeaveRequest')->where('accountBookId', $companyId)->where('employeeId', $employee->id)
            ->where('leaveType', $data['leaveType'])->whereIn('status', ['PENDING', 'APPROVED'])
            ->where('startDate', '>=', $yearStart->toDateString())->where('startDate', '<', $yearEnd->toDateString());
        if ($existing) {
            $prior->where('id', '<>', $existing->id);
        }
        $used = $prior->get(['startDate', 'endDate'])->sum(fn ($row) => $this->weekdays(CarbonImmutable::parse($row->startDate), CarbonImmutable::parse($row->endDate)));
        $entitlement = (float) $policy['entitlementDays'];
        $hired = $employee->startDate ? CarbonImmutable::parse($employee->startDate, 'UTC') : null;
        if ($hired && $hired->greaterThan($yearStart)) {
            $remaining = max(0, 12 - $yearStart->diffInMonths($hired));
            $entitlement *= min(12, $remaining) / 12;
        }
        if (($policies['accrualBasis'] ?? '') === 'accrual' || (($policies['accrualBasis'] ?? '') === 'first-year-accrual' && $hired && $hired->greaterThanOrEqualTo($yearStart))) {
            $elapsed = max(0, $yearStart->diffInMonths($start) + 1);
            $entitlement = min($entitlement, (float) $policy['entitlementDays'] * min(12, $elapsed) / 12);
        }
        $unit = (float) ($policies['roundingUnit'] ?? 0.5) === 1.0 ? 1.0 : 0.5;
        $entitlement = (($policies['roundingDirection'] ?? '') === 'up' ? ceil($entitlement / $unit) : floor($entitlement / $unit)) * $unit;
        if ($used + $this->weekdays($start, $end) > $entitlement) {
            throw ValidationException::withMessages(['leaveType' => 'Only '.max(0, $entitlement - $used).' leave day(s) remain in this leave year.']);
        }
    }

    private function weekdays(CarbonImmutable $start, CarbonImmutable $end): int
    {
        $count = 0;
        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            if (! $day->isWeekend()) {
                $count++;
            }
        }

        return $count;
    }

    private function requestRow(Request $request, string $id, bool $review = false): object
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $query = DB::table('AtlasHrLeaveRequest as leave')->join('AtlasEmployee as employee', function ($join): void {
            $join->on('employee.id', '=', 'leave.employeeId')->on('employee.accountBookId', '=', 'leave.accountBookId');
        })
            ->where('leave.accountBookId', $companyId)->where('employee.accountBookId', $companyId)->where('leave.id', $id);
        RecordAccess::scope($request, $query, 'AtlasHrLeaveRequest', 'leave', $review);

        return $query->select(['leave.*', 'employee.userId'])->selectSub(
            DB::table('User')->select('name')->whereColumn('User.id', 'leave.created_by_id'), 'createdBy',
        )->first() ?? abort(404);
    }

    private function manager(Request $request): bool
    {
        return ! RecordAccess::restricted($request);
    }

    private function setting(string $companyId, string $key): array
    {
        $raw = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', $key)->value('data');
        $data = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($data) ? $data : [];
    }

    private function approvalRoles(array $settings): array
    {
        if (($settings['enabled'] ?? true) === false) {
            return [];
        }
        $roles = collect($settings['steps'] ?? [])->pluck('role')->filter(fn ($role) => in_array($role, ['DIRECT_MANAGER', 'ADMIN', 'OWNER'], true))->values()->all();
        if ($roles) {
            return $roles;
        }

        return ($settings['secondApproval'] ?? false) ? [($settings['approverRole'] ?? 'ADMIN'), 'OWNER'] : [($settings['approverRole'] ?? 'ADMIN')];
    }

    private function backToList(): RedirectResponse
    {
        return redirect()->route('resources.index', ['module' => 'hr', 'resource' => 'leave']);
    }
}
