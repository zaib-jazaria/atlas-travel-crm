<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ClaimController extends Controller
{
    public function create(Request $request): InertiaResponse
    {
        return $this->form($request);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        return $this->form($request, $this->row($request, $id, true));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->save($request);

        return $this->backToList()->with('success', 'Claim submitted.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->save($request, $this->row($request, $id));

        return $this->backToList()->with('success', 'Claim updated.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $row = $this->row($request, $id);
        abort_unless($row->userId === $request->user()->id, 403, 'Only the employee who submitted this claim can remove it.');
        if (! in_array($row->status, ['PENDING', 'RETURNED'], true) || $row->approvalStep > 0) {
            throw ValidationException::withMessages(['claim' => 'Only an unreviewed or returned claim can be removed.']);
        }
        DB::table('AtlasHrClaim')->where('accountBookId', $row->accountBookId)->where('id', $id)->delete();

        return $this->backToList()->with('success', 'Claim removed.');
    }

    public function decide(Request $request, string $id): RedirectResponse
    {
        $decision = $request->validate(['decision' => ['required', 'in:APPROVED,REJECTED,RETURNED']])['decision'];
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($request, $id, $decision, $companyId): void {
            $claim = DB::table('AtlasHrClaim as claim')->join('AtlasEmployee as employee', 'employee.id', '=', 'claim.employeeId')
                ->where('claim.accountBookId', $companyId)->where('employee.accountBookId', $companyId)
                ->where('claim.id', $id)->lockForUpdate()->first(['claim.*', 'employee.userId', 'employee.managerUserId']);
            abort_unless($claim, 404);
            if ($claim->status !== 'PENDING') {
                throw ValidationException::withMessages(['claim' => 'This claim has already been reviewed.']);
            }
            abort_if($claim->userId === $request->user()->id, 403, 'You cannot approve your own claim.');
            $roles = $this->approvalRoles($this->setting($companyId, 'claims-approval'));
            abort_unless($this->canDecide($request, $roles[$claim->approvalStep] ?? 'ADMIN', $claim->managerUserId), 403);
            $nextStep = $claim->approvalStep + 1;
            $status = $decision === 'RETURNED' ? 'RETURNED' : ($decision === 'REJECTED' ? 'REJECTED' : ($nextStep >= count($roles) ? 'APPROVED' : 'PENDING'));
            $trail = json_decode($claim->reviewTrail ?: '[]', true);
            $trail[] = ['by' => $request->user()->id, 'status' => $decision, 'at' => now()->toIso8601String(), 'step' => $nextStep];
            DB::table('AtlasHrClaim')->where('accountBookId', $companyId)->where('id', $id)->where('status', 'PENDING')->update([
                'status' => $status, 'approvalStep' => $decision === 'RETURNED' ? 0 : $nextStep, 'reviewTrail' => json_encode($trail),
                'reviewedById' => in_array($status, ['PENDING', 'RETURNED'], true) ? null : $request->user()->id,
                'reviewedAt' => in_array($status, ['PENDING', 'RETURNED'], true) ? null : now(), 'updatedAt' => now(),
            ]);
        });

        return $this->backToList()->with('success', 'Claim decision saved.');
    }

    public function attachment(Request $request, string $id): BinaryFileResponse
    {
        $row = $this->row($request, $id, true);
        abort_unless($row->attachmentName && $row->attachmentMime && $row->attachmentData, 404);
        $path = tempnam(sys_get_temp_dir(), 'atlas-claim-');
        file_put_contents($path, is_resource($row->attachmentData) ? stream_get_contents($row->attachmentData) : $row->attachmentData);

        return response()->download($path, $row->attachmentName, ['Content-Type' => $row->attachmentMime])->deleteFileAfterSend(true);
    }

    private function form(Request $request, ?object $row = null): InertiaResponse
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $employeeQuery = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('employmentStatus', 'ACTIVE');
        if (! $this->manager($request)) {
            $employeeQuery->where('userId', $request->user()->id);
        }
        $employee = $row ? DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $row->employeeId)->first(['userId', 'managerUserId']) : null;
        $roles = $this->approvalRoles($this->setting($companyId, 'claims-approval'));
        $general = $this->setting($companyId, 'claims-general');
        $customSettings = $this->setting($companyId, 'claims-custom-fields');
        $claim = $row ? collect($row)->except(['attachmentData', 'attachmentMime'])->all() : null;
        if ($claim) {
            $claim['customValues'] = is_string($row->customValues) ? (json_decode($row->customValues, true) ?: []) : ($row->customValues ?: []);
        }

        return Inertia::render('Hr/ClaimForm', [
            'claim' => $claim,
            'employees' => $employeeQuery->orderBy('fullName')->get(['id', 'fullName', 'employeeNo']),
            'categories' => collect($general['categories'] ?? [])->filter(fn ($item) => ($item['enabled'] ?? true) !== false)->pluck('name')->values(),
            'mileageCategory' => ($general['mileageEnabled'] ?? false) ? ($general['mileageCategory'] ?? null) : null,
            'customFields' => collect($customSettings['fields'] ?? [])->filter(fn ($item) => ($item['enabled'] ?? true) !== false)
                ->map(fn ($item) => ['name' => (string) ($item['name'] ?? ''), 'type' => (string) ($item['type'] ?? 'text'), 'required' => (bool) ($item['required'] ?? false)])->values(),
            'canEdit' => ! $row || ($this->manager($request) || $employee?->userId === $request->user()->id),
            'canDelete' => $row && $employee?->userId === $request->user()->id,
            'canDecide' => (bool) ($row && $row->status === 'PENDING' && $employee && $employee->userId !== $request->user()->id
                && $this->canDecide($request, $roles[$row->approvalStep] ?? 'ADMIN', $employee->managerUserId)),
        ]);
    }

    private function save(Request $request, ?object $existing = null): void
    {
        $data = $request->validate([
            'employeeId' => ['required', 'uuid'], 'claimDate' => ['required', 'date_format:Y-m-d'],
            'category' => ['required', 'string', 'max:100'], 'description' => ['required', 'string', 'max:5000'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999.99'], 'receiptRef' => ['nullable', 'string', 'max:120'],
            'distanceKm' => ['nullable', 'numeric', 'gt:0'], 'attachment' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg', 'max:3072'],
            'customValues' => ['nullable', 'array'], 'customValues.*' => ['nullable', 'string', 'max:1000'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($request, $existing, $data, $companyId): void {
            $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $data['employeeId'])->lockForUpdate()->first();
            abort_unless($employee, 404);
            abort_unless($employee->employmentStatus === 'ACTIVE', 422, 'Choose an active employee.');
            abort_if(! $this->manager($request) && $employee->userId !== $request->user()->id, 403);
            if ($existing && (! in_array($existing->status, ['PENDING', 'RETURNED'], true) || $existing->approvalStep > 0)) {
                throw ValidationException::withMessages(['claim' => 'Only an unreviewed or returned claim can be edited.']);
            }
            $general = $this->setting($companyId, 'claims-general');
            $approval = $this->setting($companyId, 'claims-approval');
            $categories = $general['categories'] ?? null;
            $category = collect(is_array($categories) ? $categories : [])->first(fn ($item) => strcasecmp((string) ($item['name'] ?? ''), $data['category']) === 0);
            if (is_array($categories) && $categories && (! $category || ($category['enabled'] ?? true) === false)) {
                throw ValidationException::withMessages(['category' => 'Choose an enabled claim category.']);
            }
            $amount = (float) $data['amount'];
            if (($general['mileageEnabled'] ?? false) && strcasecmp((string) ($general['mileageCategory'] ?? ''), $data['category']) === 0) {
                if (empty($data['distanceKm']) || (float) ($general['mileageRate'] ?? 0) <= 0) {
                    throw ValidationException::withMessages(['distanceKm' => 'Enter mileage distance and configure a rate.']);
                }
                $amount = round((float) $data['distanceKm'] * (float) $general['mileageRate'], 2);
            }
            if (($general['requireAttachment'] ?? false) && ! $request->hasFile('attachment') && ! $existing?->attachmentName) {
                throw ValidationException::withMessages(['attachment' => 'Attach a receipt to submit this claim.']);
            }
            $customSettings = $this->setting($companyId, 'claims-custom-fields');
            $allowedFields = collect($customSettings['fields'] ?? [])->filter(fn ($item) => ($item['enabled'] ?? true) !== false);
            $customValues = [];
            foreach ($allowedFields as $field) {
                $name = (string) ($field['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $value = trim((string) (($data['customValues'] ?? [])[$name] ?? ''));
                if (($field['required'] ?? false) && $value === '') {
                    throw ValidationException::withMessages(['customValues' => "{$name} is required."]);
                }
                if ($value !== '') {
                    if (($field['type'] ?? 'text') === 'number' && ! is_numeric($value)) {
                        throw ValidationException::withMessages(['customValues' => "{$name} must be a number."]);
                    }
                    if (($field['type'] ?? 'text') === 'date' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                        throw ValidationException::withMessages(['customValues' => "{$name} must be a date."]);
                    }
                    $customValues[$name] = $value;
                }
            }
            $this->checkLimits($companyId, $employee->id, $data, $existing, $category, $general, $amount);
            $now = now();
            $values = ['employeeId' => $employee->id, 'claimDate' => $data['claimDate'], 'category' => trim($data['category']),
                'description' => trim($data['description']), 'amount' => $amount, 'receiptRef' => trim($data['receiptRef'] ?? '') ?: null,
                'distanceKm' => $data['distanceKm'] ?? null, 'customValues' => json_encode($customValues), 'updatedAt' => $now];
            if ($request->hasFile('attachment')) {
                $file = $request->file('attachment');
                $values['attachmentName'] = substr(preg_replace('/[^A-Za-z0-9._-]/', '_', $file->getClientOriginalName()), 0, 120);
                $values['attachmentMime'] = $file->getMimeType();
                $values['attachmentData'] = file_get_contents($file->getRealPath());
            }
            if ($existing) {
                if ($existing->status === 'RETURNED') {
                    $values += ['status' => 'PENDING', 'approvalStep' => 0, 'reviewedById' => null, 'reviewedAt' => null];
                }
                DB::table('AtlasHrClaim')->where('accountBookId', $companyId)->where('id', $existing->id)->update($values);
            } else {
                DB::table('AtlasHrClaim')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId, ...$values,
                    'status' => count($this->approvalRoles($approval)) ? 'PENDING' : 'APPROVED', 'approvalStep' => 0, 'createdAt' => $now]);
            }
        });
    }

    private function checkLimits(string $companyId, string $employeeId, array $data, ?object $existing, ?array $category, array $general, float $amount): void
    {
        if (! $category) {
            return;
        }
        if ((float) ($category['transactionLimit'] ?? 0) > 0 && $amount > (float) $category['transactionLimit']) {
            throw ValidationException::withMessages(['amount' => 'This claim exceeds the category transaction limit.']);
        }
        $date = CarbonImmutable::parse($data['claimDate'], 'UTC');
        $cutoff = min(28, max(1, (int) ($general['limitCutoffDay'] ?? 1)));
        $monthStart = $date->setDay($cutoff)->startOfDay();
        if ($date->lessThan($monthStart)) {
            $monthStart = $monthStart->subMonth();
        }
        $yearStart = $date->startOfYear()->setDay($cutoff);
        if ($date->lessThan($yearStart)) {
            $yearStart = $yearStart->subYear();
        }
        foreach ([['limit' => 'monthlyLimit', 'start' => $monthStart, 'end' => $monthStart->addMonth()], ['limit' => 'yearlyLimit', 'start' => $yearStart, 'end' => $yearStart->addYear()]] as $period) {
            $limit = (float) ($category[$period['limit']] ?? 0);
            if ($limit <= 0) {
                continue;
            }
            $query = DB::table('AtlasHrClaim')->where('accountBookId', $companyId)->where('employeeId', $employeeId)
                ->where('category', $data['category'])->where('status', '<>', 'REJECTED')
                ->where('claimDate', '>=', $period['start']->toDateString())->where('claimDate', '<', $period['end']->toDateString());
            if ($existing) {
                $query->where('id', '<>', $existing->id);
            }
            if ((float) $query->sum('amount') + $amount > $limit) {
                throw ValidationException::withMessages(['amount' => 'This claim exceeds the category limit.']);
            }
        }
    }

    private function row(Request $request, string $id, bool $review = false): object
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $query = DB::table('AtlasHrClaim as claim')->join('AtlasEmployee as employee', 'employee.id', '=', 'claim.employeeId')
            ->where('claim.accountBookId', $companyId)->where('employee.accountBookId', $companyId)->where('claim.id', $id);
        if (! $this->manager($request)) {
            $query->where(function ($filter) use ($request, $review): void {
                $filter->where('employee.userId', $request->user()->id);
                if ($review) {
                    $filter->orWhere('employee.managerUserId', $request->user()->id);
                }
            });
        }

        return $query->first(['claim.*', 'employee.userId']) ?? abort(404);
    }

    private function canDecide(Request $request, string $requiredRole, ?string $managerUserId): bool
    {
        $role = $request->attributes->get('atlas.role');

        return match ($requiredRole) {
            'DIRECT_MANAGER' => $managerUserId === $request->user()->id,
            'OWNER' => $role === 'OWNER',
            default => in_array($role, ['OWNER', 'ADMIN'], true),
        };
    }

    private function manager(Request $request): bool
    {
        return in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true);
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

        return $roles ?: (($settings['secondApproval'] ?? false) ? [($settings['approverRole'] ?? 'ADMIN'), 'OWNER'] : [($settings['approverRole'] ?? 'ADMIN')]);
    }

    private function backToList(): RedirectResponse
    {
        return redirect()->route('resources.index', ['module' => 'hr', 'resource' => 'claims']);
    }
}
