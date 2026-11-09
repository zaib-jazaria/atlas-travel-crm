<?php

namespace App\Services\Hr;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LeaveWorkflowService
{
    /** @param array{name: string, mime: string, data: string}|null $attachment */
    public function submit(string $companyId, string $userId, string $role, array $data, ?array $attachment = null): string
    {
        if ($attachment !== null && (! in_array($attachment['mime'] ?? '', ['application/pdf', 'image/png', 'image/jpeg'], true)
            || strlen($attachment['data'] ?? '') > 3 * 1024 * 1024)) {
            throw ValidationException::withMessages(['attachment' => 'Leave attachments must be PDF, PNG or JPG and no larger than 3 MB.']);
        }
        $data = validator($data, [
            'employeeId' => ['required', 'uuid'], 'leaveType' => ['required', 'string', 'max:100'],
            'startDate' => ['required', 'date_format:Y-m-d'], 'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'reason' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        return DB::transaction(function () use ($companyId, $userId, $role, $data, $attachment): string {
            $employee = $this->assertApplicable($companyId, $userId, $role, $data, $attachment !== null, true);
            $approval = $this->setting($companyId, 'leave-approval');
            $id = (string) Str::uuid();
            $now = now();
            $values = ['id' => $id, 'accountBookId' => $companyId, 'employeeId' => $employee->id,
                'leaveType' => trim($data['leaveType']), 'startDate' => $data['startDate'], 'endDate' => $data['endDate'],
                'reason' => trim($data['reason'] ?? '') ?: null, 'status' => count($this->approvalRoles($approval)) ? 'PENDING' : 'APPROVED',
                'approvalStep' => 0, 'created_by_id' => $userId, 'created_at' => $now->toDateString(), 'createdAt' => $now, 'updatedAt' => $now];
            if ($attachment) {
                $values['attachmentName'] = substr(preg_replace('/[^A-Za-z0-9._-]/', '_', $attachment['name']), 0, 120);
                $values['attachmentMime'] = $attachment['mime'];
                $values['attachmentData'] = $attachment['data'];
            }
            DB::table('AtlasHrLeaveRequest')->insert($values);

            return $id;
        }, 3);
    }

    public function validateApplication(string $companyId, string $userId, string $role, array $data, bool $hasAttachment): object
    {
        $data = validator($data, [
            'employeeId' => ['required', 'uuid'], 'leaveType' => ['required', 'string', 'max:100'],
            'startDate' => ['required', 'date_format:Y-m-d'], 'endDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'reason' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        return $this->assertApplicable($companyId, $userId, $role, $data, $hasAttachment, false);
    }

    public function decide(string $companyId, string $userId, string $role, string $requestId, string $decision, ?string $reason = null): array
    {
        abort_unless(in_array($decision, ['APPROVED', 'REJECTED', 'RETURNED'], true), 422);

        return DB::transaction(function () use ($companyId, $userId, $role, $requestId, $decision, $reason): array {
            $row = $this->validateDecision($companyId, $userId, $role, $requestId, $decision, $reason, true);
            $roles = $this->approvalRoles($this->setting($companyId, 'leave-approval'));
            $nextStep = $row->approvalStep + 1;
            $administrativeFinalApproval = $decision === 'APPROVED' && in_array($role, ['OWNER', 'ADMIN'], true) && $nextStep < count($roles);
            if ($administrativeFinalApproval) {
                $nextStep = count($roles);
            }
            $status = $decision === 'RETURNED' ? 'RETURNED' : ($decision === 'REJECTED' ? 'REJECTED' : ($nextStep >= count($roles) ? 'APPROVED' : 'PENDING'));
            $trail = json_decode($row->reviewTrail ?: '[]', true);
            $trail[] = ['by' => $userId, 'status' => $decision, 'at' => now()->toIso8601String(), 'step' => $nextStep, 'reason' => trim($reason ?? '') ?: null];
            if ($administrativeFinalApproval) {
                $trail[array_key_last($trail)]['administrative_final_approval'] = true;
                $trail[array_key_last($trail)]['from_step'] = (int) $row->approvalStep;
            }
            DB::table('AtlasHrLeaveRequest')->where('accountBookId', $companyId)->where('id', $requestId)->where('status', 'PENDING')->update([
                'status' => $status, 'approvalStep' => $decision === 'RETURNED' ? 0 : $nextStep, 'reviewTrail' => json_encode($trail),
                'reviewedById' => in_array($status, ['PENDING', 'RETURNED'], true) ? null : $userId, 'reviewedAt' => in_array($status, ['PENDING', 'RETURNED'], true) ? null : now(), 'updatedAt' => now(),
            ]);

            return ['request_id' => $requestId, 'employee' => $row->fullName, 'status' => $status, 'approval_step' => $nextStep,
                'decision' => $decision, 'reason' => trim($reason ?? '') ?: null, 'url' => '/modules/hr/leave'];
        }, 3);
    }

    public function validateDecision(string $companyId, string $userId, string $role, string $requestId, string $decision, ?string $reason = null, bool $lock = false): object
    {
        validator(['decision' => $decision, 'reason' => $reason], ['decision' => ['required', 'in:APPROVED,REJECTED,RETURNED'], 'reason' => ['nullable', 'string', 'max:5000']])->validate();
        if ($lock) {
            $employeeId = DB::table('AtlasHrLeaveRequest')->where('accountBookId', $companyId)->where('id', $requestId)->value('employeeId');
            DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $employeeId)->lockForUpdate()->first();
        }
        $query = DB::table('AtlasHrLeaveRequest as leave')->join('AtlasEmployee as employee', function ($join): void {
            $join->on('employee.id', '=', 'leave.employeeId')->on('employee.accountBookId', '=', 'leave.accountBookId');
        })
            ->where('leave.accountBookId', $companyId)->where('employee.accountBookId', $companyId)->where('leave.id', $requestId);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first(['leave.*', 'employee.userId', 'employee.managerUserId', 'employee.fullName']);
        abort_unless($row, 404);
        if ($row->status !== 'PENDING') {
            throw ValidationException::withMessages(['leave' => 'This request has already been reviewed.']);
        }
        abort_if($row->userId === $userId, 403, 'You cannot review your own leave.');
        $settings = $this->setting($companyId, 'leave-approval');
        $requiredRole = $this->approvalRoles($settings)[$row->approvalStep] ?? 'ADMIN';
        abort_unless(in_array($role, ['OWNER', 'ADMIN'], true) || match ($requiredRole) {
            'DIRECT_MANAGER' => $row->managerUserId === $userId,
            'OWNER' => $role === 'OWNER',
            default => in_array($role, ['OWNER', 'ADMIN'], true),
        }, 403);
        if ($decision !== 'APPROVED' && ($settings['requireReason'] ?? false) && ! trim($reason ?? '')) {
            throw ValidationException::withMessages(['reason' => 'A reason is required by the leave approval settings.']);
        }
        if ($decision === 'APPROVED') {
            $this->assertApplicable($companyId, $userId, $role, [
                'employeeId' => $row->employeeId, 'leaveType' => $row->leaveType, 'startDate' => $row->startDate,
                'endDate' => $row->endDate, 'reason' => $row->reason,
            ], ! empty($row->attachmentName), false, $row->id);
        }

        return $row;
    }

    public function assertNoOverlap(string $companyId, string $employeeId, string $startDate, string $endDate, ?string $exceptId = null): void
    {
        $overlap = DB::table('AtlasHrLeaveRequest')->where('accountBookId', $companyId)->where('employeeId', $employeeId)
            ->whereIn('status', ['PENDING', 'APPROVED'])->where('startDate', '<=', $endDate)->where('endDate', '>=', $startDate)
            ->when($exceptId !== null, fn ($query) => $query->where('id', '<>', $exceptId))->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['startDate' => 'These dates overlap an existing pending or approved leave request.']);
        }
    }

    /** @return array<string, mixed> */
    public function balance(string $companyId, string $userId, string $role, ?string $employeeName = null): array
    {
        $query = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('employmentStatus', 'ACTIVE');
        if (! $this->manager($role)) {
            $query->where('userId', $userId);
        } elseif ($employeeName) {
            $query->whereRaw('LOWER("fullName") = ?', [mb_strtolower(trim($employeeName))]);
        } else {
            $query->where('userId', $userId);
        }
        $employees = $query->limit(3)->get();
        if ($employees->count() !== 1) {
            return ['needs_selection' => true, 'candidates' => $employees->map(fn ($row) => ['employee_id' => $row->id, 'name' => $row->fullName])->values()->all()];
        }
        $employee = $employees->first();
        $policies = $this->setting($companyId, 'leave-policies');
        $general = $this->setting($companyId, 'leave-general');
        $startMonth = min(12, max(1, (int) ($general['yearStartMonth'] ?? 1)));
        $today = CarbonImmutable::now('Asia/Kuala_Lumpur');
        $year = $today->month >= $startMonth ? $today->year : $today->year - 1;
        $yearStart = CarbonImmutable::create($year, $startMonth, 1, 0, 0, 0, 'UTC');
        $yearEnd = $yearStart->addYear();
        $balances = [];
        foreach (($policies['policies'] ?? []) as $policy) {
            if (($policy['enabled'] ?? true) === false) {
                continue;
            }
            $entitlement = (float) ($policy['entitlementDays'] ?? 0);
            $used = DB::table('AtlasHrLeaveRequest')->where('accountBookId', $companyId)->where('employeeId', $employee->id)
                ->where('leaveType', $policy['name'])->whereIn('status', ['PENDING', 'APPROVED'])
                ->where('startDate', '>=', $yearStart->toDateString())->where('startDate', '<', $yearEnd->toDateString())->get(['startDate', 'endDate'])
                ->sum(fn ($row) => $this->weekdays(CarbonImmutable::parse($row->startDate), CarbonImmutable::parse($row->endDate)));
            $hired = $employee->startDate ? CarbonImmutable::parse($employee->startDate, 'UTC') : null;
            if ($hired && $hired->greaterThan($yearStart)) {
                $remainingMonths = max(0, 12 - $yearStart->diffInMonths($hired));
                $entitlement *= min(12, $remainingMonths) / 12;
            }
            if (($policies['accrualBasis'] ?? '') === 'accrual' || (($policies['accrualBasis'] ?? '') === 'first-year-accrual' && $hired && $hired->greaterThanOrEqualTo($yearStart))) {
                $elapsed = max(0, $yearStart->diffInMonths($today) + 1);
                $entitlement = min($entitlement, (float) $policy['entitlementDays'] * min(12, $elapsed) / 12);
            }
            $unit = (float) ($policies['roundingUnit'] ?? 0.5) === 1.0 ? 1.0 : 0.5;
            $entitlement = (($policies['roundingDirection'] ?? '') === 'up' ? ceil($entitlement / $unit) : floor($entitlement / $unit)) * $unit;
            $balances[] = ['leave_type' => $policy['name'], 'entitled_days' => $entitlement, 'used_or_pending_days' => $used,
                'remaining_days' => max(0, $entitlement - $used)];
        }

        return ['employee' => $employee->fullName, 'balances' => $balances];
    }

    /** @return list<array<string, mixed>> */
    public function pending(string $companyId, string $userId, string $role): array
    {
        $rows = DB::table('AtlasHrLeaveRequest as leave')->join('AtlasEmployee as employee', function ($join): void {
            $join->on('employee.id', '=', 'leave.employeeId')->on('employee.accountBookId', '=', 'leave.accountBookId');
        })
            ->where('leave.accountBookId', $companyId)->where('employee.accountBookId', $companyId)->where('leave.status', 'PENDING')
            ->where(fn ($query) => $query->whereNull('employee.userId')->orWhere('employee.userId', '<>', $userId));

        return $rows->orderBy('leave.startDate')->limit(100)->get(['leave.id', 'leave.leaveType', 'leave.startDate', 'leave.endDate',
            'leave.reason', 'leave.approvalStep', 'employee.fullName', 'employee.managerUserId'])->filter(function ($row) use ($companyId, $userId, $role): bool {
                $settings = $this->setting($companyId, 'leave-approval');
                $requiredRole = $this->approvalRoles($settings)[$row->approvalStep] ?? 'ADMIN';

                return in_array($role, ['OWNER', 'ADMIN'], true) || match ($requiredRole) {
                    'DIRECT_MANAGER' => $row->managerUserId === $userId,
                    'OWNER' => $role === 'OWNER',
                    default => in_array($role, ['OWNER', 'ADMIN'], true),
                };
            })->map(fn ($row) => (array) $row)->values()->all();
    }

    public function workingDays(string $startDate, string $endDate): int
    {
        return $this->weekdays(CarbonImmutable::parse($startDate), CarbonImmutable::parse($endDate));
    }

    private function assertEntitlement(string $companyId, object $employee, array $data, ?array $policy, array $policies, array $general, CarbonImmutable $start, CarbonImmutable $end, ?string $exceptId = null): void
    {
        if (! $policy || (float) ($policy['entitlementDays'] ?? 0) <= 0) {
            return;
        }
        $month = min(12, max(1, (int) ($general['yearStartMonth'] ?? 1)));
        $year = $start->month >= $month ? $start->year : $start->year - 1;
        $yearStart = CarbonImmutable::create($year, $month, 1, 0, 0, 0, 'UTC');
        $yearEnd = $yearStart->addYear();
        $used = DB::table('AtlasHrLeaveRequest')->where('accountBookId', $companyId)->where('employeeId', $employee->id)
            ->when($exceptId !== null, fn ($query) => $query->where('id', '<>', $exceptId))
            ->where('leaveType', $data['leaveType'])->whereIn('status', ['PENDING', 'APPROVED'])
            ->where('startDate', '>=', $yearStart->toDateString())->where('startDate', '<', $yearEnd->toDateString())
            ->get(['startDate', 'endDate'])->sum(fn ($row) => $this->weekdays(CarbonImmutable::parse($row->startDate), CarbonImmutable::parse($row->endDate)));
        $entitlement = (float) $policy['entitlementDays'];
        $hired = $employee->startDate ? CarbonImmutable::parse($employee->startDate, 'UTC') : null;
        if ($hired && $hired->greaterThan($yearStart)) {
            $remainingMonths = max(0, 12 - $yearStart->diffInMonths($hired));
            $entitlement *= min(12, $remainingMonths) / 12;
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

    private function assertApplicable(string $companyId, string $userId, string $role, array $data, bool $hasAttachment, bool $lock, ?string $exceptId = null): object
    {
        $query = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $data['employeeId']);
        if ($lock) {
            $query->lockForUpdate();
        }
        $employee = $query->first();
        abort_unless($employee, 404);
        abort_unless($employee->employmentStatus === 'ACTIVE', 422, 'Choose an active employee.');
        abort_if($exceptId === null && ! $this->manager($role) && $employee->userId !== $userId, 403);
        $start = CarbonImmutable::parse($data['startDate'], 'UTC');
        $end = CarbonImmutable::parse($data['endDate'], 'UTC');
        if ($start->diffInDays($end) >= 366) {
            throw ValidationException::withMessages(['endDate' => 'A leave request cannot exceed one year.']);
        }
        $approval = $this->setting($companyId, 'leave-approval');
        $policies = $this->setting($companyId, 'leave-policies');
        $general = $this->setting($companyId, 'leave-general');
        if ($exceptId === null && ($approval['requireReason'] ?? false) && ! trim($data['reason'] ?? '')) {
            throw ValidationException::withMessages(['reason' => 'A reason is required by the leave settings.']);
        }
        $configured = $policies['policies'] ?? null;
        $policy = collect(is_array($configured) ? $configured : [])->first(fn ($item) => strcasecmp((string) ($item['name'] ?? ''), $data['leaveType']) === 0);
        if (is_array($configured) && (! $policy || ($policy['enabled'] ?? true) === false)) {
            throw ValidationException::withMessages(['leaveType' => 'Choose an enabled leave policy.']);
        }
        if (($policy['attachmentRequired'] ?? false) && ! $hasAttachment) {
            throw ValidationException::withMessages(['attachment' => 'This leave policy requires an attachment.']);
        }
        $notice = max(0, (int) ($policies['minimumNoticeDays'] ?? 0));
        if ($exceptId === null && $notice && strcasecmp($data['leaveType'], 'emergency') !== 0
            && CarbonImmutable::now('UTC')->startOfDay()->diffInDays($start, false) < $notice) {
            throw ValidationException::withMessages(['startDate' => "Apply at least {$notice} days before leave starts."]);
        }
        $this->assertNoOverlap($companyId, $employee->id, $data['startDate'], $data['endDate'], $exceptId);
        $this->assertEntitlement($companyId, $employee, $data, $policy, $policies, $general, $start, $end, $exceptId);

        return $employee;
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

    private function manager(string $role): bool
    {
        return in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true);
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
}
