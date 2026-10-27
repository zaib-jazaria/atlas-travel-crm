<?php

namespace App\Services\Assistant;

use App\Services\Hr\PayrollWorkflowService;
use Illuminate\Support\Facades\DB;

final class AssistantPayrollActions
{
    public function __construct(private PayrollWorkflowService $payroll) {}

    public function validate(string $name, AssistantActor $actor, array $arguments): array
    {
        $fields = $name === 'payroll.period.open.v1' ? ['year', 'month']
            : ['runId', 'year', 'month', 'employeeId', 'employeeName', ...PayrollWorkflowService::LINE_AMOUNTS];
        $args = array_intersect_key($arguments, array_flip($fields));
        $args = validator($args, [
            'runId' => ['nullable', 'uuid'], 'year' => ['nullable', 'integer', 'between:2000,2100'],
            'month' => ['nullable', 'integer', 'between:1,12'], 'employeeId' => ['nullable', 'uuid'],
            'employeeName' => ['nullable', 'string', 'max:200'],
            ...array_fill_keys(PayrollWorkflowService::LINE_AMOUNTS, ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:999999999.99']),
        ])->validate();
        if ($name === 'payroll.period.open.v1') {
            $missing = array_values(array_filter(['year', 'month'], fn (string $field): bool => ! isset($args[$field])));
            if ($missing === []) {
                $args = $this->payroll->validatePeriod($args);
            }

            return [...$args, '_missing_fields' => $missing];
        }

        $missing = [];
        $run = DB::table('AtlasPayrollRun')->where('accountBookId', $actor->companyId)
            ->when(! empty($args['runId']), fn ($query) => $query->where('id', $args['runId']))
            ->when(empty($args['runId']) && isset($args['year'], $args['month']),
                fn ($query) => $query->where('year', $args['year'])->where('month', $args['month']))
            ->when(empty($args['runId']) && ! isset($args['year'], $args['month']), fn ($query) => $query->whereRaw('1 = 0'))
            ->first();
        if (! $run) {
            $missing[] = 'runId';
            unset($args['runId']);
        } else {
            abort_if($run->status !== 'DRAFT', 409, 'Approved payroll is locked.');
            $args['runId'] = $run->id;
            $args['year'] = $run->year;
            $args['month'] = $run->month;
        }
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('employmentStatus', 'ACTIVE');
        if (! empty($args['employeeId'])) {
            $employees->where('id', $args['employeeId']);
        } elseif (filled($args['employeeName'] ?? null)) {
            foreach (preg_split('/\s+/u', trim($args['employeeName']), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $employees->whereRaw('LOWER("fullName") LIKE ?', ['%'.addcslashes(mb_strtolower($word), '%_\\').'%']);
            }
        } else {
            $employees->whereRaw('1 = 0');
        }
        $matches = $employees->orderBy('fullName')->limit(10)->get(['id', 'fullName', 'employeeNo']);
        if ($matches->count() !== 1) {
            unset($args['employeeId']);
            $missing[] = 'employeeName';
            $args['_candidate_selections'] = $matches->map(fn ($row): array => [
                'employeeId' => $row->id, 'employeeName' => $row->fullName, 'employeeNo' => $row->employeeNo,
            ])->all();
        } else {
            $args['employeeId'] = $matches->first()->id;
            $args['employeeName'] = $matches->first()->fullName;
        }
        foreach (PayrollWorkflowService::LINE_AMOUNTS as $field) {
            if (! isset($args[$field])) {
                $missing[] = $field;
            }
        }
        if ($missing === []) {
            $values = $this->payroll->validateLine($actor->companyId, $args);
            $args = [...$args, ...$values];
        }
        $args['_missing_fields'] = array_values(array_unique($missing));

        return $args;
    }

    public function preview(string $name, array $args): array
    {
        if (($args['_missing_fields'] ?? []) !== []) {
            return ['title' => $name === 'payroll.period.open.v1' ? 'Payroll period details needed' : 'Payroll figures needed',
                'summary' => 'Complete the missing payroll details before review.', 'side_effects' => []];
        }
        if ($name === 'payroll.period.open.v1') {
            return ['title' => 'Open payroll period', 'summary' => sprintf('Open the payroll period for %04d-%02d.', $args['year'], $args['month']),
                'year' => $args['year'], 'month' => $args['month'], 'side_effects' => []];
        }

        return ['title' => 'Save reviewed payroll figures',
            'summary' => sprintf('Save payroll figures for %s in %04d-%02d.', $args['employeeName'], $args['year'], $args['month']),
            'employee' => $args['employeeName'], 'year' => $args['year'], 'month' => $args['month'],
            'figures_myr' => array_intersect_key($args, array_flip(PayrollWorkflowService::LINE_AMOUNTS)), 'side_effects' => []];
    }

    public function fingerprint(string $name, AssistantActor $actor, array $args): array
    {
        $run = DB::table('AtlasPayrollRun')->where('accountBookId', $actor->companyId)
            ->when($name === 'payroll.period.open.v1', fn ($query) => $query->where('year', $args['year'])->where('month', $args['month']))
            ->when($name === 'payroll.line.save.v1', fn ($query) => $query->where('id', $args['runId']))->first();
        $employee = $name === 'payroll.line.save.v1' ? DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('id', $args['employeeId'])->first() : null;
        $line = $run && $employee ? DB::table('AtlasPayrollLine')->where('payrollRunId', $run->id)->where('employeeId', $employee->id)->first() : null;

        return ['run_hash' => $run ? hash('sha256', json_encode((array) $run)) : null,
            'employee_hash' => $employee ? hash('sha256', json_encode((array) $employee)) : null,
            'line_hash' => $line ? hash('sha256', json_encode((array) $line)) : null];
    }

    public function execute(string $name, AssistantActor $actor, array $args): array
    {
        if ($name === 'payroll.period.open.v1') {
            $run = $this->payroll->openPeriod($actor->companyId, $actor->user->id, $args);

            return ['payroll_run_id' => $run->id, 'year' => $run->year, 'month' => $run->month,
                'status' => $run->status, 'url' => route('payroll.index', ['run' => $run->id, 'year' => $run->year], false)];
        }
        $line = $this->payroll->saveLine($actor->companyId, $args);

        return ['payroll_run_id' => $args['runId'], 'payroll_line_id' => $line->id,
            'employee' => $args['employeeName'], 'year' => $args['year'], 'month' => $args['month'],
            'status' => 'DRAFT', 'url' => route('payroll.index', ['run' => $args['runId'], 'year' => $args['year']], false)];
    }

    public function read(AssistantActor $actor, array $arguments): array
    {
        $args = validator(array_intersect_key($arguments, array_flip(['year', 'month', 'runId', 'employeeName'])), [
            'year' => ['nullable', 'integer', 'between:2000,2100'], 'month' => ['nullable', 'integer', 'between:1,12'],
            'runId' => ['nullable', 'uuid'], 'employeeName' => ['nullable', 'string', 'max:200'],
        ])->validate();
        if (filled($args['employeeName'] ?? null)) {
            $terms = preg_split('/\s+/u', trim($args['employeeName']));
            $lines = DB::table('AtlasPayrollLine as line')
                ->join('AtlasPayrollRun as run', function ($join) use ($actor): void {
                    $join->on('run.id', '=', 'line.payrollRunId')->where('run.accountBookId', '=', $actor->companyId);
                })
                ->join('AtlasEmployee as employee', function ($join) use ($actor): void {
                    $join->on('employee.id', '=', 'line.employeeId')->where('employee.accountBookId', '=', $actor->companyId);
                })
                ->when(isset($args['year']), fn ($query) => $query->where('run.year', $args['year']))
                ->when(isset($args['month']), fn ($query) => $query->where('run.month', $args['month']))
                ->when(isset($args['runId']), fn ($query) => $query->where('run.id', $args['runId']));
            foreach ($terms as $term) {
                $lines->whereRaw('LOWER(employee."fullName") LIKE ? ESCAPE \'\\\'', ['%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($term)).'%']);
            }
            $matches = $lines->orderByDesc('run.year')->orderByDesc('run.month')->orderBy('employee.fullName')->limit(100)
                ->get(['run.id as runId', 'run.year', 'run.month', 'run.status', 'run.approvedAt',
                    'employee.fullName as employee', 'employee.employeeNo', ...array_map(fn ($field) => 'line.'.$field, PayrollWorkflowService::LINE_AMOUNTS)]);
            $periods = $matches->unique('runId')->map(fn ($row): array => ['year' => $row->year, 'month' => $row->month,
                'status' => $row->status, 'approvedAt' => $row->approvedAt,
                'open' => route('payroll.index', ['run' => $row->runId, 'year' => $row->year], false)])->values()->all();
            $payrollLines = $matches->map(function ($row): array {
                $line = (array) $row;
                unset($line['runId'], $line['status'], $line['approvedAt']);

                return $line;
            })->all();

            return ['payroll_periods' => $periods, 'payroll_lines' => $payrollLines];
        }
        $runs = DB::table('AtlasPayrollRun')->where('accountBookId', $actor->companyId)
            ->when(isset($args['year']), fn ($query) => $query->where('year', $args['year']))
            ->when(isset($args['month']), fn ($query) => $query->where('month', $args['month']))
            ->when(isset($args['runId']), fn ($query) => $query->where('id', $args['runId']))
            ->orderByDesc('year')->orderByDesc('month')->limit(24)->get(['id', 'year', 'month', 'status', 'approvedAt']);
        $periods = $runs->map(fn ($run): array => ['year' => $run->year, 'month' => $run->month, 'status' => $run->status,
            'approvedAt' => $run->approvedAt, 'open' => route('payroll.index', ['run' => $run->id, 'year' => $run->year], false)])->all();
        $selected = $runs->count() === 1 && (isset($args['runId']) || isset($args['year'], $args['month'])) ? $runs->first() : null;
        $lines = $selected ? DB::table('AtlasPayrollLine as line')->join('AtlasEmployee as employee', function ($join) use ($actor): void {
            $join->on('employee.id', '=', 'line.employeeId')->where('employee.accountBookId', '=', $actor->companyId);
        })->where('line.payrollRunId', $selected->id)->orderBy('employee.fullName')->limit(100)
            ->get(['employee.fullName as employee', 'employee.employeeNo', ...array_map(fn ($field) => 'line.'.$field, PayrollWorkflowService::LINE_AMOUNTS)])
            ->map(fn ($row): array => (array) $row)->all() : [];

        return ['payroll_periods' => $periods, 'payroll_lines' => $lines];
    }
}
