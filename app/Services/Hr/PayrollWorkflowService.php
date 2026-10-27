<?php

namespace App\Services\Hr;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PayrollWorkflowService
{
    public const LINE_AMOUNTS = ['grossWages', 'epfEmployee', 'epfEmployer', 'socsoEmployee', 'socsoEmployer', 'eisEmployee', 'eisEmployer', 'pcb', 'cp38', 'skbbkEmployee'];

    public function validatePeriod(array $data): array
    {
        return validator($data, ['year' => ['required', 'integer', 'between:2000,2100'], 'month' => ['required', 'integer', 'between:1,12']])->validate();
    }

    public function openPeriod(string $companyId, string $userId, array $data): object
    {
        $period = $this->validatePeriod($data);

        return DB::transaction(function () use ($companyId, $userId, $period): object {
            DB::table('AtlasPayrollRun')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'year' => $period['year'], 'month' => $period['month'],
                'status' => 'DRAFT', 'createdById' => $userId, 'createdAt' => now(), 'updatedAt' => now(),
            ]);

            return DB::table('AtlasPayrollRun')->where('accountBookId', $companyId)
                ->where('year', $period['year'])->where('month', $period['month'])->firstOrFail();
        }, 3);
    }

    public function validateLine(string $companyId, array $data, bool $lock = false): array
    {
        $rules = ['runId' => ['required', 'uuid'], 'employeeId' => ['required', 'uuid']];
        foreach (self::LINE_AMOUNTS as $field) {
            $rules[$field] = ['required', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999.99'];
        }
        $values = validator($data, $rules)->validate();
        $runQuery = DB::table('AtlasPayrollRun')->where('accountBookId', $companyId)->where('id', $values['runId']);
        $employeeQuery = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $values['employeeId'])->where('employmentStatus', 'ACTIVE');
        if ($lock) {
            $runQuery->lockForUpdate();
            $employeeQuery->lockForUpdate();
        }
        $run = $runQuery->first();
        abort_unless($run, 404, 'Payroll period was not found in this company.');
        abort_if($run->status !== 'DRAFT', 409, 'Approved payroll is locked.');
        abort_unless($employeeQuery->first(['id']), 422, 'Choose an active employee in this company.');
        $deductions = collect(['epfEmployee', 'socsoEmployee', 'eisEmployee', 'pcb', 'cp38', 'skbbkEmployee'])
            ->sum(fn (string $field): int => (int) round((float) $values[$field] * 100));
        if ($deductions > (int) round((float) $values['grossWages'] * 100)) {
            throw ValidationException::withMessages(['grossWages' => 'Employee deductions exceed gross wages.']);
        }
        foreach (self::LINE_AMOUNTS as $field) {
            $values[$field] = number_format((float) $values[$field], 2, '.', '');
        }

        return $values;
    }

    public function saveLine(string $companyId, array $data): object
    {
        return DB::transaction(function () use ($companyId, $data): object {
            $values = $this->validateLine($companyId, $data, true);
            $existing = DB::table('AtlasPayrollLine')->where('payrollRunId', $values['runId'])
                ->where('employeeId', $values['employeeId'])->lockForUpdate()->first();
            $amounts = array_intersect_key($values, array_flip(self::LINE_AMOUNTS));
            $amounts['source'] = 'MANUAL_REVIEWED';
            $amounts['updatedAt'] = now();
            if ($existing) {
                DB::table('AtlasPayrollLine')->where('id', $existing->id)->update($amounts);
                $id = $existing->id;
            } else {
                $id = (string) Str::uuid();
                DB::table('AtlasPayrollLine')->insert(['id' => $id, 'payrollRunId' => $values['runId'],
                    'employeeId' => $values['employeeId'], ...$amounts, 'createdAt' => now()]);
            }

            return DB::table('AtlasPayrollLine')->where('id', $id)->firstOrFail();
        }, 3);
    }
}
