<?php

namespace App\Services\Hr;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ClaimWorkflowService
{
    public function setting(string $companyId, string $key): array
    {
        $value = DB::table('AtlasHrSetting')->where('accountBookId', $companyId)->where('key', $key)->value('data');
        $value = is_string($value) ? json_decode($value, true) : $value;

        return is_array($value) ? $value : [];
    }

    public function approvalRoles(string $companyId): array
    {
        $settings = $this->setting($companyId, 'claims-approval');
        if (($settings['enabled'] ?? true) === false) {
            return [];
        }
        $roles = collect($settings['steps'] ?? [])->pluck('role')->filter(fn ($role) => in_array($role, ['DIRECT_MANAGER', 'ADMIN', 'OWNER'], true))->values()->all();

        return $roles ?: (($settings['secondApproval'] ?? false) ? [($settings['approverRole'] ?? 'ADMIN'), 'OWNER'] : [($settings['approverRole'] ?? 'ADMIN')]);
    }

    public function canReview(string $role, string $userId, ?string $managerId, string $requiredRole): bool
    {
        return in_array($role, ['ADMIN', 'OWNER'], true) || match ($requiredRole) {
            'DIRECT_MANAGER' => $managerId === $userId,
            default => false,
        };
    }

    public function validateApplication(string $companyId, string $userId, string $role, array $data, bool $hasAttachment, ?object $existing = null, bool $review = false): array
    {
        $data = validator($data, [
            'employeeId' => ['required', 'uuid'], 'claimDate' => ['required', 'date_format:Y-m-d'],
            'category' => ['required', 'string', 'max:100'], 'description' => ['required', 'string', 'max:5000'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999.99'], 'receiptRef' => ['nullable', 'string', 'max:120'],
            'distanceKm' => ['nullable', 'numeric', 'gt:0', 'max:999999999.99'],
            'customValues' => ['nullable', 'array'], 'customValues.*' => ['nullable', 'string', 'max:1000'],
        ])->validate();
        $employee = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $data['employeeId'])->first();
        abort_unless($employee, 404);
        abort_unless($employee->employmentStatus === 'ACTIVE', 422, 'Choose an active employee.');
        abort_if(! $review && ! in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true) && $employee->userId !== $userId, 403);
        $general = $this->setting($companyId, 'claims-general');
        $categories = $general['categories'] ?? null;
        $category = collect(is_array($categories) ? $categories : [])->first(fn ($item) => strcasecmp((string) ($item['name'] ?? ''), $data['category']) === 0);
        if (is_array($categories) && $categories && (! $category || ($category['enabled'] ?? true) === false)) {
            throw ValidationException::withMessages(['category' => 'Choose an enabled claim category.']);
        }
        $data['category'] = $category['name'] ?? trim($data['category']);
        $amount = round((float) $data['amount'], 2);
        if (($general['mileageEnabled'] ?? false) && strcasecmp((string) ($general['mileageCategory'] ?? ''), $data['category']) === 0) {
            if (empty($data['distanceKm']) || (float) ($general['mileageRate'] ?? 0) <= 0) {
                throw ValidationException::withMessages(['distanceKm' => 'Enter mileage distance and configure a rate.']);
            }
            $amount = round((float) $data['distanceKm'] * (float) $general['mileageRate'], 2);
        }
        if ($amount <= 0 || $amount > 999999999.99) {
            throw ValidationException::withMessages(['amount' => 'Choose a positive claim amount within the supported limit.']);
        }
        if (($general['requireAttachment'] ?? false) && ! $hasAttachment) {
            throw ValidationException::withMessages(['attachment' => 'Attach a receipt to submit this claim.']);
        }
        $values = [];
        foreach (($this->setting($companyId, 'claims-custom-fields')['fields'] ?? []) as $field) {
            if (($field['enabled'] ?? true) === false || empty($field['name'])) {
                continue;
            }
            $name = $field['name'];
            $value = trim((string) (($data['customValues'] ?? [])[$name] ?? ''));
            if (($field['required'] ?? false) && $value === '') {
                throw ValidationException::withMessages(['customValues' => $name.' is required.']);
            }
            if ($value !== '') {
                validator(['customValues' => $value], ['customValues' => match ($field['type'] ?? 'text') {
                    'number' => ['numeric'], 'date' => ['date_format:Y-m-d'], default => ['string', 'max:1000'],
                }])->validate();
                $values[$name] = $value;
            }
        }
        $this->checkLimits($companyId, $employee->id, $data, $existing, $category, $general, $amount);

        return ['employeeId' => $employee->id, 'claimDate' => $data['claimDate'], 'category' => $data['category'],
            'description' => trim($data['description']), 'amount' => number_format($amount, 2, '.', ''),
            'receiptRef' => trim($data['receiptRef'] ?? '') ?: null, 'distanceKm' => isset($data['distanceKm']) ? (string) $data['distanceKm'] : null, 'customValues' => $values];
    }

    public function save(string $companyId, string $userId, string $role, array $data, ?array $attachment = null, ?string $id = null): string
    {
        if ($attachment && (! in_array($attachment['mime'] ?? '', ['application/pdf', 'image/png', 'image/jpeg'], true) || strlen($attachment['data'] ?? '') > 3 * 1024 * 1024)) {
            throw ValidationException::withMessages(['attachment' => 'Receipts must be PDF, PNG or JPG and no larger than 3 MB.']);
        }

        return DB::transaction(function () use ($companyId, $userId, $role, $data, $attachment, $id): string {
            DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $data['employeeId'] ?? '')->lockForUpdate()->first();
            $existing = $id ? DB::table('AtlasHrClaim')->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->first() : null;
            abort_if($id && ! $existing, 404);
            if ($existing) {
                $owner = DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $existing->employeeId)->value('userId');
                abort_unless(in_array($role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true) || $owner === $userId, 403);
                if (! in_array($existing->status, ['PENDING', 'RETURNED'], true) || $existing->approvalStep > 0) {
                    throw ValidationException::withMessages(['claim' => 'Only an unreviewed or returned claim can be edited.']);
                }
            }
            $values = $this->validateApplication($companyId, $userId, $role, $data, $attachment !== null || ! empty($existing?->attachmentName), $existing);
            $values['customValues'] = json_encode($values['customValues']);
            $values['updatedAt'] = now();
            if ($attachment) {
                $values += ['attachmentName' => substr(preg_replace('/[^A-Za-z0-9._-]/', '_', $attachment['name']), 0, 120),
                    'attachmentMime' => $attachment['mime'], 'attachmentData' => $attachment['data']];
            }
            if ($existing) {
                if ($existing->status === 'RETURNED') {
                    $values += ['status' => 'PENDING', 'approvalStep' => 0, 'reviewedById' => null, 'reviewedAt' => null];
                }
                DB::table('AtlasHrClaim')->where('accountBookId', $companyId)->where('id', $id)->update($values);
            } else {
                $id = (string) Str::uuid();
                DB::table('AtlasHrClaim')->insert(['id' => $id, 'accountBookId' => $companyId, ...$values,
                    'status' => count($this->approvalRoles($companyId)) ? 'PENDING' : 'APPROVED', 'approvalStep' => 0, 'createdAt' => now()]);
            }

            return $id;
        }, 3);
    }

    public function validateDecision(string $companyId, string $userId, string $role, string $id, string $decision, ?string $reason = null, bool $lock = false): object
    {
        validator(['decision' => $decision, 'reason' => $reason], ['decision' => ['required', 'in:APPROVED,REJECTED,RETURNED'], 'reason' => ['nullable', 'string', 'max:5000']])->validate();
        if ($lock) {
            $employeeId = DB::table('AtlasHrClaim')->where('accountBookId', $companyId)->where('id', $id)->value('employeeId');
            DB::table('AtlasEmployee')->where('accountBookId', $companyId)->where('id', $employeeId)->lockForUpdate()->first();
        }
        $query = DB::table('AtlasHrClaim as c')->join('AtlasEmployee as e', 'e.id', '=', 'c.employeeId')
            ->where('c.accountBookId', $companyId)->where('e.accountBookId', $companyId)->where('c.id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first(['c.*', 'e.userId', 'e.managerUserId', 'e.fullName']);
        abort_unless($row, 404);
        if ($row->status !== 'PENDING') {
            throw ValidationException::withMessages(['claim' => 'This claim has already been reviewed.']);
        }
        abort_if($row->userId === $userId, 403, 'You cannot review your own claim.');
        abort_unless($this->canReview($role, $userId, $row->managerUserId, $this->approvalRoles($companyId)[$row->approvalStep] ?? 'ADMIN'), 403);
        if (($this->setting($companyId, 'claims-approval')['requireReason'] ?? false) && ! trim($reason ?? '')) {
            throw ValidationException::withMessages(['reason' => 'A review reason is required by the claim settings.']);
        }
        if ($decision === 'APPROVED') {
            $data = (array) $row;
            $data['customValues'] = is_string($row->customValues) ? json_decode($row->customValues, true) : ($row->customValues ?? []);
            $values = $this->validateApplication($companyId, $userId, $role, $data, ! empty($row->attachmentName), $row, true);
            if ((float) $values['amount'] !== (float) $row->amount) {
                throw ValidationException::withMessages(['amount' => 'The mileage rate changed. Update and review the claim amount first.']);
            }
        }

        return $row;
    }

    public function decide(string $companyId, string $userId, string $role, string $id, string $decision, ?string $reason = null): array
    {
        return DB::transaction(function () use ($companyId, $userId, $role, $id, $decision, $reason): array {
            $row = $this->validateDecision($companyId, $userId, $role, $id, $decision, $reason, true);
            $roles = $this->approvalRoles($companyId);
            $step = (int) $row->approvalStep + 1;
            $final = $decision === 'APPROVED' && in_array($role, ['OWNER', 'ADMIN'], true) && $step < count($roles);
            if ($final) {
                $step = count($roles);
            }
            $status = match ($decision) {
                'RETURNED' => 'RETURNED', 'REJECTED' => 'REJECTED', default => $step >= count($roles) ? 'APPROVED' : 'PENDING'
            };
            $trail = json_decode($row->reviewTrail ?: '[]', true);
            $entry = ['by' => $userId, 'status' => $decision, 'at' => now()->toIso8601String(), 'step' => $step, 'reason' => trim($reason ?? '') ?: null];
            if ($final) {
                $entry += ['administrative_final_approval' => true, 'from_step' => (int) $row->approvalStep];
            }
            $trail[] = $entry;
            DB::table('AtlasHrClaim')->where('accountBookId', $companyId)->where('id', $id)->update([
                'status' => $status, 'approvalStep' => $decision === 'RETURNED' ? 0 : $step, 'reviewTrail' => json_encode($trail),
                'reviewedById' => in_array($status, ['PENDING', 'RETURNED'], true) ? null : $userId,
                'reviewedAt' => in_array($status, ['PENDING', 'RETURNED'], true) ? null : now(), 'updatedAt' => now(),
            ]);

            return ['claim_id' => $id, 'employee' => $row->fullName, 'status' => $status, 'amount' => $row->amount, 'reason' => trim($reason ?? '') ?: null, 'url' => '/modules/hr/claims'];
        }, 3);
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
}
