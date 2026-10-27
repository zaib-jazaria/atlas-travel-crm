<?php

namespace App\Services\Assistant;

use App\Services\Hr\ClaimWorkflowService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AssistantClaimActions
{
    public function __construct(private ClaimWorkflowService $claims) {}

    public function validate(string $name, AssistantActor $actor, array $arguments, ?string $messageId): array
    {
        $fields = $name === 'claim.apply.v1' ? ['employeeId', 'employeeName', 'claimDate', 'category', 'description', 'amount', 'receiptRef', 'distanceKm', 'customValues', 'attachmentId']
            : ['requestId', 'employeeName', 'claimDate', 'category', 'decision', 'reason'];
        $args = array_intersect_key($arguments, array_flip($fields));
        $args = validator($args, [
            'employeeId' => ['nullable', 'uuid'], 'employeeName' => ['nullable', 'string', 'max:200'], 'requestId' => ['nullable', 'uuid'],
            'claimDate' => ['nullable', 'date_format:Y-m-d'], 'category' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:5000'], 'amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999.99'],
            'receiptRef' => ['nullable', 'string', 'max:120'], 'distanceKm' => ['nullable', 'numeric', 'gt:0', 'max:999999999.99'],
            'customValues' => ['nullable', 'array'], 'customValues.*' => ['nullable', 'string', 'max:1000'], 'attachmentId' => ['nullable', 'uuid'],
            'decision' => ['nullable', 'in:APPROVED,REJECTED'], 'reason' => ['nullable', 'string', 'max:5000'],
        ])->validate();
        if ($name === 'claim.decide.v1') {
            return $this->decision($actor, $args);
        }
        $missing = [];
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('employmentStatus', 'ACTIVE');
        if (! in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)) {
            $employees->where('userId', $actor->user->id);
        }
        $authorizedEmployees = clone $employees;
        $employeeName = trim($args['employeeName'] ?? '');
        if (! empty($args['employeeId'])) {
            $employees->where('id', $args['employeeId']);
        } elseif ($employeeName === '' || in_array(mb_strtolower($employeeName), ['me', 'myself', 'saya', 'diri saya'], true)) {
            $employees->where('userId', $actor->user->id);
        } else {
            foreach (preg_split('/\s+/u', $employeeName, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $employees->whereRaw('LOWER("fullName") LIKE ?', ['%'.addcslashes(mb_strtolower($word), '%_\\').'%']);
            }
        }
        $matches = $employees->orderBy('fullName')->limit(10)->get(['id', 'fullName', 'employeeNo']);
        $suggested = false;
        if ($matches->isEmpty() && $employeeName !== '' && empty($args['employeeId'])) {
            $suggested = true;
            $suggestions = [];
            $nameWords = preg_split('/[^\pL\pN]+/u', mb_strtolower($employeeName), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($authorizedEmployees->orderBy('fullName')->cursor() as $employee) {
                $storedWords = preg_split('/[^\pL\pN]+/u', mb_strtolower($employee->fullName), -1, PREG_SPLIT_NO_EMPTY);
                foreach ($nameWords as $nameWord) {
                    if (mb_strlen($nameWord) < 4 || $nameWord === 'demo') {
                        continue;
                    }
                    foreach ($storedWords as $storedWord) {
                        if ($this->nearNameWord($nameWord, $storedWord)) {
                            $suggestions[$employee->id] = $employee;
                            break 2;
                        }
                    }
                }
                if (count($suggestions) >= 10) {
                    break;
                }
            }
            $matches = collect(array_values($suggestions));
        }
        if ($matches->count() !== 1 || $suggested) {
            unset($args['employeeId']);
            $missing[] = 'employeeName';
            $args['_candidate_selections'] = $matches->map(fn ($row): array => ['employeeId' => $row->id, 'employeeName' => $row->fullName, 'employeeNo' => $row->employeeNo])->all();
        } else {
            $args['employeeId'] = $matches->first()->id;
            $args['employeeName'] = $matches->first()->fullName;
        }
        $general = $this->claims->setting($actor->companyId, 'claims-general');
        $category = collect($general['categories'] ?? [])->first(fn ($item) => ($item['enabled'] ?? true) !== false
            && strcasecmp((string) ($item['name'] ?? ''), (string) ($args['category'] ?? '')) === 0);
        if ($category) {
            $args['category'] = $category['name'];
        } elseif (empty($general['categories']) && filled($args['category'] ?? null)) {
            $args['category'] = trim($args['category']);
        } else {
            $missing[] = 'category';
        }
        $mileage = ($general['mileageEnabled'] ?? false) && strcasecmp((string) ($general['mileageCategory'] ?? ''), (string) ($args['category'] ?? '')) === 0;
        if ($mileage) {
            if (empty($args['distanceKm']) || (float) ($general['mileageRate'] ?? 0) <= 0) {
                $missing[] = 'distanceKm';
            } else {
                $args['amount'] = number_format(round((float) $args['distanceKm'] * (float) $general['mileageRate'], 2), 2, '.', '');
            }
        }
        foreach (['claimDate', 'description', 'amount'] as $field) {
            if (! isset($args[$field]) || trim((string) $args[$field]) === '') {
                $missing[] = $field;
            }
        }
        $attachment = $this->attachment($actor, $messageId, $args['attachmentId'] ?? null);
        if ($attachment) {
            $args['attachmentId'] = $attachment->id;
        }
        if (($general['requireAttachment'] ?? false) && ! $attachment) {
            $missing[] = 'attachment';
        }
        foreach (($this->claims->setting($actor->companyId, 'claims-custom-fields')['fields'] ?? []) as $field) {
            if (($field['enabled'] ?? true) !== false && ($field['required'] ?? false) && ! filled(($args['customValues'] ?? [])[$field['name']] ?? null)) {
                $missing[] = 'customValues.'.$field['name'];
            }
        }
        if ($missing === []) {
            $clean = $this->claims->validateApplication($actor->companyId, $actor->user->id, $actor->role, $args, $attachment !== null);
            $args = [...$args, ...$clean];
        }
        $args['_missing_fields'] = array_values(array_unique($missing));

        return $args;
    }

    private function nearNameWord(string $requested, string $stored): bool
    {
        if (abs(strlen($requested) - strlen($stored)) > 1 || strlen($stored) < 4) {
            return false;
        }
        if (levenshtein($requested, $stored) <= 1) {
            return true;
        }
        if (strlen($requested) !== strlen($stored)) {
            return false;
        }
        for ($index = 0; $index < strlen($requested) - 1; $index++) {
            $swapped = $requested;
            [$swapped[$index], $swapped[$index + 1]] = [$swapped[$index + 1], $swapped[$index]];
            if ($swapped === $stored) {
                return true;
            }
        }

        return false;
    }

    private function decision(AssistantActor $actor, array $args): array
    {
        $missing = [];
        if (empty($args['decision'])) {
            $missing[] = 'decision';
        }
        if (empty($args['requestId']) && empty($args['employeeName']) && empty($args['claimDate']) && empty($args['category'])) {
            $missing[] = 'requestId';
        }
        if ($missing !== []) {
            return [...$args, '_missing_fields' => $missing];
        }
        $query = DB::table('AtlasHrClaim as c')->join('AtlasEmployee as e', 'e.id', '=', 'c.employeeId')
            ->where('c.accountBookId', $actor->companyId)->where('e.accountBookId', $actor->companyId)->where('c.status', 'PENDING');
        if (! empty($args['requestId'])) {
            $query->where('c.id', $args['requestId']);
        } else {
            $self = in_array(mb_strtolower(trim($args['employeeName'] ?? '')), ['me', 'myself', 'saya', 'diri saya'], true);
            if ($self) {
                $query->where('e.userId', $actor->user->id);
            }
            foreach ($self ? [] : preg_split('/\s+/u', trim($args['employeeName'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $query->whereRaw('LOWER(e."fullName") LIKE ?', ['%'.addcslashes(mb_strtolower($word), '%_\\').'%']);
            }
            foreach (['claimDate', 'category'] as $field) {
                if (! empty($args[$field])) {
                    $query->whereRaw('LOWER(c."'.$field.'") = ?', [mb_strtolower($args[$field])]);
                }
            }
        }
        $candidates = $query->limit(21)->get(['c.id', 'c.claimDate', 'c.category', 'c.amount', 'e.fullName']);
        $truncated = $candidates->count() === 21;
        $rows = $candidates->filter(function ($row) use ($actor): bool {
            try {
                $this->claims->validateDecision($actor->companyId, $actor->user->id, $actor->role, $row->id, 'REJECTED', 'Authorization check');

                return true;
            } catch (HttpException|ValidationException) {
                return false;
            }
        });
        if ($truncated || $rows->count() !== 1) {
            return [...$args, '_missing_fields' => ['requestId'], '_candidate_selections' => $rows->map(fn ($row): array => [
                'requestId' => $row->id, 'employeeName' => $row->fullName, 'claimDate' => $row->claimDate, 'category' => $row->category, 'amount' => $row->amount,
            ])->values()->all()];
        }
        $args['requestId'] = $rows->first()->id;
        if (($args['decision'] === 'REJECTED' || ($this->claims->setting($actor->companyId, 'claims-approval')['requireReason'] ?? false)) && ! trim($args['reason'] ?? '')) {
            return [...$args, '_missing_fields' => ['reason']];
        }
        $this->claims->validateDecision($actor->companyId, $actor->user->id, $actor->role, $args['requestId'], $args['decision'], $args['reason'] ?? null);

        return [...$args, '_missing_fields' => []];
    }

    public function preview(string $name, AssistantActor $actor, array $args): array
    {
        if (($args['_missing_fields'] ?? []) !== []) {
            return ['title' => 'Claim details needed', 'summary' => 'Complete the missing details before reviewing this claim action.'];
        }
        if ($name === 'claim.apply.v1') {
            return ['title' => 'Submit claim', 'summary' => 'Submit a claim for '.$args['employeeName'].'.', 'employee' => $args['employeeName'],
                'claim_date' => $args['claimDate'], 'category' => $args['category'], 'amount_myr' => $args['amount'], 'description' => $args['description'],
                'receipt_reference' => $args['receiptRef'] ?? null, 'distance_km' => $args['distanceKm'] ?? null, 'custom_fields' => $args['customValues'] ?? [],
                'receipt' => isset($args['attachmentId']) ? $this->attachment($actor, null, $args['attachmentId'])?->original_name : null, 'side_effects' => []];
        }
        $row = DB::table('AtlasHrClaim as c')->join('AtlasEmployee as e', 'e.id', '=', 'c.employeeId')->where('c.accountBookId', $actor->companyId)
            ->where('e.accountBookId', $actor->companyId)->where('c.id', $args['requestId'])->first(['c.*', 'e.fullName']);

        return ['title' => $args['decision'] === 'APPROVED' ? 'Approve claim' : 'Reject claim',
            'summary' => ($args['decision'] === 'APPROVED' ? 'Approve' : 'Reject').' the claim for '.$row->fullName.'.',
            'employee' => $row->fullName, 'claim_date' => $row->claimDate, 'category' => $row->category, 'amount_myr' => $row->amount,
            'description' => $row->description, 'review_reason' => $args['reason'] ?? null, 'side_effects' => []];
    }

    public function fingerprint(string $name, AssistantActor $actor, array $args): array
    {
        $row = $name === 'claim.apply.v1' ? DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('id', $args['employeeId'])->first()
            : DB::table('AtlasHrClaim')->where('accountBookId', $actor->companyId)->where('id', $args['requestId'])->first();
        if ($row && isset($row->attachmentData)) {
            $row->attachmentData = hash('sha256', is_resource($row->attachmentData) ? stream_get_contents($row->attachmentData) : $row->attachmentData);
        }
        $employee = $name === 'claim.decide.v1' && $row ? DB::table('AtlasEmployee')->where('accountBookId', $actor->companyId)->where('id', $row->employeeId)->first() : null;

        return ['target_hash' => hash('sha256', json_encode((array) $row)), 'employee_hash' => hash('sha256', json_encode((array) $employee)),
            'settings_hash' => hash('sha256', json_encode(DB::table('AtlasHrSetting')->where('accountBookId', $actor->companyId)
                ->whereIn('key', ['claims-general', 'claims-approval', 'claims-custom-fields'])->orderBy('key')->get(['key', 'data'])->all()))];
    }

    public function execute(string $name, AssistantActor $actor, array $args): array
    {
        if ($name === 'claim.decide.v1') {
            return $this->claims->decide($actor->companyId, $actor->user->id, $actor->role, $args['requestId'], $args['decision'], $args['reason'] ?? null);
        }
        $proof = $this->attachment($actor, null, $args['attachmentId'] ?? null);
        $attachment = $proof ? ['name' => $proof->original_name, 'mime' => $proof->mime_type, 'data' => Storage::disk($proof->disk)->get($proof->storage_path)] : null;
        $id = $this->claims->save($actor->companyId, $actor->user->id, $actor->role, $args, $attachment);

        return ['claim_id' => $id, 'status' => DB::table('AtlasHrClaim')->where('accountBookId', $actor->companyId)->where('id', $id)->value('status'), 'url' => '/modules/hr/claims'];
    }

    private function attachment(AssistantActor $actor, ?string $messageId, ?string $id): ?object
    {
        $query = DB::table('atlas_ai_attachments as a')->join('atlas_ai_messages as m', 'm.id', '=', 'a.message_id')
            ->join('atlas_ai_conversations as c', 'c.id', '=', 'm.conversation_id')->where('c.account_book_id', $actor->companyId)->where('c.user_id', $actor->user->id)->where('a.account_book_id', $actor->companyId);
        if ($messageId) {
            $conversationId = DB::table('atlas_ai_messages')->where('id', $messageId)->value('conversation_id');
            $query->where('c.id', $conversationId);
        }
        if ($id) {
            $query->where('a.id', $id);
        } elseif ($messageId) {
            $query->where('m.id', $messageId);
        } else {
            return null;
        }
        $row = $query->orderByDesc('a.created_at')->first(['a.*']);
        if ($id && ! $row) {
            throw ValidationException::withMessages(['attachmentId' => 'Choose a receipt uploaded in this chat.']);
        }
        if ($row && (! Storage::disk($row->disk)->exists($row->storage_path) || $row->size_bytes > 3 * 1024 * 1024 || ! in_array($row->mime_type, ['application/pdf', 'image/png', 'image/jpeg'], true))) {
            throw ValidationException::withMessages(['attachment' => 'Choose an available PDF, PNG or JPG receipt no larger than 3 MB.']);
        }

        if ($row && ! hash_equals($row->sha256, hash('sha256', Storage::disk($row->disk)->get($row->storage_path)))) {
            throw ValidationException::withMessages(['attachment' => 'The receipt changed. Upload it again and review the claim.']);
        }

        return $row;
    }
}
