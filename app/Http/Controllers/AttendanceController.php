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
            'mode' => ['nullable', 'in:WORK,VISIT'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;
        $visitSettings = $this->settings($companyId, 'attendance-visits');
        if (($data['mode'] ?? 'WORK') === 'VISIT' && ! ($visitSettings['visitsEnabled'] ?? false)) {
            throw ValidationException::withMessages(['mode' => 'Site visits are not enabled.']);
        }
        if (! $this->withinConfiguredWindow(now('UTC')->timezone('Asia/Kuala_Lumpur'), $visitSettings['clockInStart'] ?? null, $visitSettings['clockInEnd'] ?? null)) {
            throw ValidationException::withMessages(['attendance' => 'Clock-in is outside the configured clock-in window.']);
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
                'shiftStart' => null, 'shiftEnd' => null,
                'mode' => $data['mode'] ?? 'WORK',
            ]);
        });

        return back()->with('success', 'Clocked in.');
    }

    public function clockOut(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'breakMinutes' => ['nullable', 'integer', 'between:0,720'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;
        $settings = $this->settings($companyId, 'attendance-general');
        $rules = $this->settings($companyId, 'attendance-visits');
        DB::transaction(function () use ($request, $data, $companyId, $settings, $rules): void {
            $employee = $this->selfEmployee($request, true);
            $open = DB::table('AtlasHrAttendance')->where('accountBookId', $companyId)->where('employeeId', $employee->id)
                ->whereNull('clockOut')->orderByDesc('clockIn')->lockForUpdate()->first();
            if (! $open) {
                throw ValidationException::withMessages(['attendance' => 'No open clock-in was found.']);
            }

            $clockOut = now();
            $startedAt = CarbonImmutable::parse($open->clockIn);
            $clockOutLocal = CarbonImmutable::instance($clockOut)->timezone('Asia/Kuala_Lumpur');
            $startedAtLocal = $startedAt->timezone('UTC')->timezone('Asia/Kuala_Lumpur');
            $isOvernightSession = ! $startedAtLocal->isSameDay($clockOutLocal);
            if (! $isOvernightSession && ! $this->withinConfiguredWindow($clockOutLocal, $rules['clockOutStart'] ?? null, $rules['clockOutEnd'] ?? null)) {
                throw ValidationException::withMessages(['attendance' => 'Clock-out is outside the configured clock-out window.']);
            }

            // Carbon 3 returns fractional minutes; the database stores workedMinutes as an integer.
            // Calculate whole elapsed minutes from timestamps to keep the value integral.
            $rawMinutes = max(0, intdiv($clockOut->getTimestamp() - $startedAt->getTimestamp(), 60));
            $breakMinutes = (int) ($data['breakMinutes'] ?? 0);
            if ($breakMinutes > $rawMinutes) {
                throw ValidationException::withMessages(['breakMinutes' => 'Break time cannot exceed the elapsed clock-in period.']);
            }
            $minutes = $rawMinutes - $breakMinutes;
            $unit = in_array((int) ($settings['timeRoundingMinutes'] ?? 0), [5, 10, 15, 30], true)
                ? (int) $settings['timeRoundingMinutes'] : 0;
            if ($unit > 0) {
                $minutes = (int) (round($minutes / $unit) * $unit);
            }
            $exceedsLongDayThreshold = $minutes > 720;
            // Completed attendance (including ordinary overtime) is payroll-ready
            // automatically. Only unusually long sessions need manager review.
            $autoApprove = ! $exceedsLongDayThreshold;
            $reviewNote = match (true) {
                $exceedsLongDayThreshold => 'Manual review required: recorded work exceeds 12 hours for this day.',
                $autoApprove => 'Automatically approved at clock-out.',
                default => null,
            };
            DB::table('AtlasHrAttendance')->where('id', $open->id)->whereNull('clockOut')->update([
                'clockOut' => $clockOut, 'clockOutNote' => trim($data['note'] ?? '') ?: null,
                'breakMinutes' => $breakMinutes, 'workedMinutes' => $minutes,
                'status' => $autoApprove ? 'APPROVED' : 'PENDING',
                'reviewedById' => null, 'reviewedAt' => $autoApprove ? now() : null,
                'reviewNote' => $reviewNote,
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

    public function decide(Request $request, string $id): RedirectResponse
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        $data = $request->validate([
            'decision' => ['required', 'in:APPROVED,REJECTED'],
            'reason' => ['nullable', 'string', 'max:1000', 'required_if:decision,REJECTED'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;

        DB::transaction(function () use ($request, $data, $companyId, $id): void {
            $record = DB::table('AtlasHrAttendance')->where('accountBookId', $companyId)->where('id', $id)
                ->lockForUpdate()->first(['id', 'clockOut', 'status']);
            abort_unless($record, 404);
            abort_unless($record->clockOut && $record->status === 'PENDING', 409, 'Only completed pending attendance can be reviewed.');

            DB::table('AtlasHrAttendance')->where('id', $id)->where('accountBookId', $companyId)->update([
                'status' => $data['decision'], 'reviewedById' => $request->user()->id,
                'reviewedAt' => now(), 'reviewNote' => trim((string) ($data['reason'] ?? '')) ?: null,
            ]);
        }, 3);

        return back()->with('success', $data['decision'] === 'APPROVED' ? 'Attendance approved for payroll.' : 'Attendance rejected and excluded from payroll.');
    }

    private function withinConfiguredWindow(\DateTimeInterface $at, mixed $from, mixed $to): bool
    {
        if (! $from && ! $to) {
            return true;
        }
        $time = CarbonImmutable::instance($at)->format('H:i');
        $from = is_string($from) && preg_match('/^\d{2}:\d{2}$/D', $from) ? $from : null;
        $to = is_string($to) && preg_match('/^\d{2}:\d{2}$/D', $to) ? $to : null;
        if ($from && $to && $from > $to) {
            return $time >= $from || $time <= $to;
        }

        return (! $from || $time >= $from) && (! $to || $time <= $to);
    }
}
