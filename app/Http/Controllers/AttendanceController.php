<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AttendanceController extends Controller
{
    public function clockIn(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'shiftStart' => ['nullable', 'date'],
            'shiftEnd' => ['nullable', 'date', 'after:shiftStart'],
            'mode' => ['nullable', 'in:WORK,VISIT'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;
        $settings = $this->settings($companyId, 'attendance-general');
        $visitSettings = $this->settings($companyId, 'attendance-visits');
        if (($settings['requireClockInNote'] ?? false) && ! trim($data['note'] ?? '')) {
            throw ValidationException::withMessages(['note' => 'A clock-in note is required.']);
        }
        if (($settings['requireShift'] ?? false) && (empty($data['shiftStart']) || empty($data['shiftEnd']))) {
            throw ValidationException::withMessages(['shiftStart' => 'Choose a shift before clocking in.']);
        }
        if (($data['mode'] ?? 'WORK') === 'VISIT' && ! ($visitSettings['visitsEnabled'] ?? false)) {
            throw ValidationException::withMessages(['mode' => 'Site visits are not enabled.']);
        }
        if (! empty($data['shiftStart']) && isset($settings['earlyClockInMinutes'])) {
            $earliest = CarbonImmutable::parse($data['shiftStart'])->subMinutes(max(0, (int) $settings['earlyClockInMinutes']));
            if (now()->lt($earliest)) {
                throw ValidationException::withMessages(['shiftStart' => 'Clock-in is earlier than allowed for this shift.']);
            }
        }

        DB::transaction(function () use ($request, $data, $companyId): void {
            $employee = $this->selfEmployee($request, true);
            if (DB::table('AtlasHrAttendance')->where('accountBookId', $companyId)->where('employeeId', $employee->id)->whereNull('clockOut')->exists()) {
                throw ValidationException::withMessages(['attendance' => 'Clock out from the previous session first.']);
            }
            $now = now();
            DB::table('AtlasHrAttendance')->insert([
                'id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'employeeId' => $employee->id,
                'clockIn' => $now, 'createdAt' => $now, 'status' => 'PENDING',
                'note' => trim($data['note'] ?? '') ?: null,
                'shiftStart' => $data['shiftStart'] ?? null, 'shiftEnd' => $data['shiftEnd'] ?? null,
                'mode' => $data['mode'] ?? 'WORK',
            ]);
        });

        return back()->with('success', 'Clocked in.');
    }

    public function clockOut(Request $request): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $companyId = $request->attributes->get('atlas.company')->id;
        $settings = $this->settings($companyId, 'attendance-general');
        $payroll = $this->settings($companyId, 'payroll-general');
        if (($settings['requireClockOutNote'] ?? false) && ! trim($data['note'] ?? '')) {
            throw ValidationException::withMessages(['note' => 'A clock-out note is required.']);
        }

        DB::transaction(function () use ($request, $data, $companyId, $settings, $payroll): void {
            $employee = $this->selfEmployee($request, true);
            $open = DB::table('AtlasHrAttendance')->where('accountBookId', $companyId)->where('employeeId', $employee->id)
                ->whereNull('clockOut')->orderByDesc('clockIn')->lockForUpdate()->first();
            if (! $open) {
                throw ValidationException::withMessages(['attendance' => 'No open clock-in was found.']);
            }

            $clockOut = now();
            $rawMinutes = max(0, CarbonImmutable::parse($open->clockIn)->diffInMinutes($clockOut));
            $unit = in_array((int) ($settings['smallestTimeUnit'] ?? 1), [10, 15, 30], true) ? (int) $settings['smallestTimeUnit'] : 1;
            $rounding = $settings['roundingMode'] ?? 'none';
            $minutes = match ($rounding) {
                'up' => (int) (ceil($rawMinutes / $unit) * $unit),
                'down' => (int) (floor($rawMinutes / $unit) * $unit),
                default => (int) $rawMinutes,
            };
            $standardMinutes = ((float) ($payroll['standardWorkingHours'] ?? 8)) * 60;
            $autoApprove = ($settings['autoApproval'] ?? false) && $open->shiftStart && $open->shiftEnd
                && $minutes >= $standardMinutes / 2 && $minutes <= 720;
            DB::table('AtlasHrAttendance')->where('id', $open->id)->whereNull('clockOut')->update([
                'clockOut' => $clockOut, 'clockOutNote' => trim($data['note'] ?? '') ?: null,
                'workedMinutes' => $minutes, 'status' => $autoApprove ? 'APPROVED' : 'PENDING',
            ]);
        });

        return back()->with('success', 'Clocked out.');
    }

    private function selfEmployee(Request $request, bool $lock = false): object
    {
        $query = DB::table('AtlasEmployee')->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('userId', $request->user()->id)->where('employmentStatus', 'ACTIVE');
        if ($lock) {
            $query->lockForUpdate();
        }

        $employee = $query->first(['id', 'fullName']);
        abort_unless($employee, 403, 'Your Atlas login must be linked to an active employee.');

        return $employee;
    }

    private function settings(string $companyId, string $key): array
    {
        $data = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', $key)->value('data');
        $decoded = is_string($data) ? json_decode($data, true) : $data;

        return is_array($decoded) ? $decoded : [];
    }
}
