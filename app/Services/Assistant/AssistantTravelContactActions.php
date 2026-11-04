<?php

namespace App\Services\Assistant;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AssistantTravelContactActions
{
    public function authorize(string $name, AssistantActor $actor, array $arguments): void
    {
        $permission = $name === 'travel.enquiry.save.v1' ? 'travel.enquiries.manage' : 'travel.travellers.manage';
        abort_unless($actor->allowsPermission($permission), 403);

        if ($name === 'travel.enquiry.save.v1') {
            abort_unless(in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);
            if (! empty($arguments['enquiryId']) && $actor->role === 'CLERK') {
                abort_unless(DB::table('TravelEnquiry')->where('accountBookId', $actor->companyId)
                    ->where('id', $arguments['enquiryId'])->where('assignedToUserId', $actor->user->id)->exists(), 404);
            }

            return;
        }

        abort_unless($name === 'travel.traveller.save.v1', 404);
        if (empty($arguments['travellerId'])) {
            abort_unless(in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        } else {
            abort_unless(in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'], true), 403);
            $traveler = DB::table('TravelCustomer')->where('accountBookId', $actor->companyId)->where('id', $arguments['travellerId']);
            if ($actor->role === 'CLERK') {
                $traveler->whereIn('id', DB::table('TravelBooking')->where('accountBookId', $actor->companyId)
                    ->where('salesUserId', $actor->user->id)->select('customerId'));
            }
            abort_unless($traveler->exists(), 404);
        }
    }

    /** @return array<string, mixed> */
    public function validate(string $name, AssistantActor $actor, array $arguments): array
    {
        return $name === 'travel.enquiry.save.v1'
            ? $this->validateEnquiry($actor, $arguments)
            : $this->validateTraveller($actor, $arguments);
    }

    /** @return array<string, mixed> */
    public function preview(string $name, array $arguments): array
    {
        $isEnquiry = $name === 'travel.enquiry.save.v1';
        $update = ! empty($arguments[$isEnquiry ? 'enquiryId' : 'travellerId']);
        $title = $isEnquiry ? ($update ? 'Update travel enquiry' : 'Create travel enquiry') : ($update ? 'Update traveller' : 'Create traveller');
        $missing = $arguments['_missing_fields'] ?? [];
        if ($missing !== []) {
            return ['title' => $title.' details needed', 'summary' => 'Review the possible matches and complete the requested details before this change can be approved.',
                'candidate_selections' => $arguments['_candidate_selections'] ?? []];
        }
        $person = $isEnquiry ? ($arguments['customerName'] ?? '') : ($arguments['travelerName'] ?? '');
        $summary = $isEnquiry
            ? sprintf('%s %s%s.', $update ? 'Update enquiry for' : 'Prepare an enquiry for', $person,
                ! empty($arguments['requestedDestination']) ? ' · '.$arguments['requestedDestination'] : '')
            : sprintf('%s traveller record for %s.', $update ? 'Update' : 'Create', $person);

        return [
            'title' => $title, 'summary' => $summary,
            'details' => array_filter([
                'email' => $arguments['customerEmail'] ?? null,
                'phone' => $arguments['customerPhone'] ?? null,
                'travelers' => $arguments['travelers'] ?? null,
                'followUpDate' => $arguments['followUpDate'] ?? null,
                'assignedToName' => $arguments['assignedToName'] ?? null,
                'status' => $arguments['status'] ?? null,
            ], fn (mixed $value): bool => $value !== null && $value !== ''),
            'side_effects' => ['Save the record only after an authorized user approves this proposal.'],
        ];
    }

    /** @return array<string, mixed> */
    public function fingerprint(string $name, AssistantActor $actor, array $arguments): array
    {
        if ($name === 'travel.enquiry.save.v1' && ! empty($arguments['enquiryId'])) {
            $row = DB::table('TravelEnquiry')->where('accountBookId', $actor->companyId)->where('id', $arguments['enquiryId'])->first();

            return ['action' => $name, 'target_id' => $row->id ?? null, 'target_hash' => $row ? hash('sha256', json_encode((array) $row)) : null];
        }
        if ($name === 'travel.traveller.save.v1' && ! empty($arguments['travellerId'])) {
            $row = DB::table('TravelCustomer')->where('accountBookId', $actor->companyId)->where('id', $arguments['travellerId'])->first();

            return ['action' => $name, 'target_id' => $row->id ?? null, 'target_hash' => $row ? hash('sha256', json_encode((array) $row)) : null];
        }

        return ['action' => $name, 'duplicate_matches' => $this->duplicateIds($name, $actor, $arguments)];
    }

    /** @return array<string, mixed> */
    public function execute(string $name, AssistantActor $actor, array $arguments): array
    {
        $validated = $this->validate($name, $actor, $arguments);
        if (($validated['_missing_fields'] ?? []) !== []) {
            throw ValidationException::withMessages(['record' => 'Resolve the possible duplicate and complete required details before approval.']);
        }

        return $name === 'travel.enquiry.save.v1'
            ? $this->saveEnquiry($actor, $validated)
            : $this->saveTraveller($actor, $validated);
    }

    /** @return array<string, mixed> */
    private function validateEnquiry(AssistantActor $actor, array $input): array
    {
        $allowed = ['enquiryId', 'customerName', 'customerEmail', 'customerPhone', 'source', 'requestedDestination',
            'requestedTravelDate', 'travelers', 'notes', 'followUpDate', 'status', 'assignedToUserId', 'assignedToName', 'confirmDuplicate'];
        $input = array_intersect_key($input, array_flip($allowed));
        $row = null;
        if (! empty($input['enquiryId'])) {
            $query = DB::table('TravelEnquiry')->where('accountBookId', $actor->companyId)->where('id', $input['enquiryId']);
            if ($actor->role === 'CLERK') {
                $query->where('assignedToUserId', $actor->user->id);
            }
            $row = $query->first();
            abort_unless($row, 404);
            $input = [...$this->enquiryValues($row), ...$input];
        }
        $input['customerName'] = trim((string) ($input['customerName'] ?? ''));
        $missing = [];
        if ($input['customerName'] === '') {
            $missing[] = 'customerName';
        }
        if (! isset($input['travelers']) || filter_var($input['travelers'], FILTER_VALIDATE_INT) === false
            || (int) $input['travelers'] < 1 || (int) $input['travelers'] > 200) {
            $missing[] = 'travelers';
        }
        if ($missing !== []) {
            $input['_missing_fields'] = array_values(array_unique($missing));

            return $input;
        }
        $input = validator($input, [
            'enquiryId' => ['nullable', 'string', 'max:80'], 'customerName' => ['required', 'string', 'min:2', 'max:150'],
            'customerEmail' => ['nullable', 'email', 'max:255'], 'customerPhone' => ['nullable', 'string', 'max:30'],
            'source' => ['nullable', 'string', 'max:100'], 'requestedDestination' => ['nullable', 'string', 'max:150'],
            'requestedTravelDate' => ['nullable', 'date_format:Y-m-d'], 'travelers' => ['required', 'integer', 'between:1,200'],
            'notes' => ['nullable', 'string', 'max:10000'], 'followUpDate' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in(['NEW', 'CONTACTED', 'QUOTED', 'WON', 'LOST'])],
            'assignedToUserId' => ['nullable', 'string', 'max:80'], 'assignedToName' => ['nullable', 'string', 'max:160'],
            'confirmDuplicate' => ['nullable', 'boolean'],
        ])->validate();
        if ($actor->role === 'CLERK') {
            $input['assignedToUserId'] = $actor->user->id;
            $input['assignedToName'] = $actor->user->name;
        } elseif (! empty($input['assignedToName'])) {
            $assignees = $this->companyUsers($actor);
            $matches = $assignees->filter(fn (object $user): bool => mb_strtolower(trim($user->name)) === mb_strtolower(trim($input['assignedToName'])))->values();
            if ($matches->count() !== 1) {
                $input['_missing_fields'] = ['assignedToName'];
                $input['_candidate_selections'] = $matches->take(5)->map(fn (object $user): array => ['assignedToUserId' => $user->id, 'assignedToName' => $user->name])->all();

                return $input;
            }
            $input['assignedToUserId'] = $matches->first()->id;
        } elseif (! empty($input['assignedToUserId'])) {
            $valid = $this->companyUsers($actor)->contains(fn (object $user): bool => $user->id === $input['assignedToUserId']);
            if (! $valid) {
                throw ValidationException::withMessages(['assignedToName' => 'Choose an active team member in this company.']);
            }
        } elseif ($row) {
            $input['assignedToUserId'] = $row->assignedToUserId;
        } else {
            $input['assignedToUserId'] = $actor->user->id;
        }

        $input['customerEmail'] = isset($input['customerEmail']) ? mb_strtolower(trim($input['customerEmail'])) : null;
        $input['customerPhone'] = isset($input['customerPhone']) ? trim($input['customerPhone']) : null;
        $input['source'] = isset($input['source']) ? trim($input['source']) : null;
        $input['requestedDestination'] = isset($input['requestedDestination']) ? trim($input['requestedDestination']) : null;
        $input['notes'] = isset($input['notes']) ? trim($input['notes']) : null;
        $input['status'] = $input['status'] ?? 'NEW';
        if (! $row && empty($input['followUpDate'])) {
            $input['followUpDate'] = $this->defaultFollowUpDate();
        }

        $duplicates = $row ? [] : $this->duplicateMatches('travel.enquiry.save.v1', $actor, $input);
        if ($duplicates !== [] && empty($input['confirmDuplicate'])) {
            $input['_missing_fields'] = ['confirmDuplicate'];
            $input['_candidate_selections'] = $duplicates;
        } else {
            $input['_missing_fields'] = [];
        }

        return $input;
    }

    /** @return array<string, mixed> */
    private function validateTraveller(AssistantActor $actor, array $input): array
    {
        $allowed = ['travellerId', 'travelerName', 'customerEmail', 'customerPhone', 'notes', 'confirmDuplicate'];
        $input = array_intersect_key($input, array_flip($allowed));
        $row = null;
        if (! empty($input['travellerId'])) {
            $query = DB::table('TravelCustomer')->where('accountBookId', $actor->companyId)->where('id', $input['travellerId']);
            if ($actor->role === 'CLERK') {
                $query->whereIn('id', DB::table('TravelBooking')->where('accountBookId', $actor->companyId)
                    ->where('salesUserId', $actor->user->id)->select('customerId'));
            }
            $row = $query->first();
            abort_unless($row, 404);
            $input = [...['travelerName' => $row->name, 'customerEmail' => $row->email, 'customerPhone' => $row->phone, 'notes' => $row->notes ?? null], ...$input];
        }
        if (trim((string) ($input['travelerName'] ?? '')) === '') {
            $input['_missing_fields'] = ['travelerName'];

            return $input;
        }
        $input = validator($input, [
            'travellerId' => ['nullable', 'string', 'max:80'], 'travelerName' => ['required', 'string', 'min:2', 'max:160'],
            'customerEmail' => ['nullable', 'email', 'max:255'], 'customerPhone' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:10000'], 'confirmDuplicate' => ['nullable', 'boolean'],
        ])->validate();
        $input['travelerName'] = trim($input['travelerName']);
        $input['customerEmail'] = isset($input['customerEmail']) ? mb_strtolower(trim($input['customerEmail'])) : null;
        $input['customerPhone'] = isset($input['customerPhone']) ? trim($input['customerPhone']) : null;
        $input['notes'] = isset($input['notes']) ? trim($input['notes']) : null;

        $duplicates = $row ? [] : $this->duplicateMatches('travel.traveller.save.v1', $actor, $input);
        if ($duplicates !== [] && empty($input['confirmDuplicate'])) {
            $input['_missing_fields'] = ['confirmDuplicate'];
            $input['_candidate_selections'] = $duplicates;
        } else {
            $input['_missing_fields'] = [];
        }

        return $input;
    }

    /** @return array<string, mixed> */
    private function saveEnquiry(AssistantActor $actor, array $input): array
    {
        $id = $input['enquiryId'] ?? null;
        $reference = $id ? DB::table('TravelEnquiry')->where('accountBookId', $actor->companyId)->where('id', $id)->value('reference') : null;
        $followUpAt = isset($input['followUpDate'])
            ? CarbonImmutable::parse($input['followUpDate'], 'Asia/Kuala_Lumpur')->setTime(9, 0)->utc()
            : null;
        $values = [
            'customerName' => $input['customerName'], 'email' => $input['customerEmail'] ?? null,
            'phone' => $input['customerPhone'] ?? null, 'source' => $input['source'] ?? null,
            'requestedDestination' => $input['requestedDestination'] ?? null,
            'requestedTravelDate' => $input['requestedTravelDate'] ?? null, 'travelers' => (int) $input['travelers'],
            'notes' => $input['notes'] ?? null, 'followUpAt' => $followUpAt,
            'status' => $input['status'] ?? 'NEW', 'assignedToUserId' => $input['assignedToUserId'], 'updatedAt' => now(),
        ];
        if ($id) {
            DB::table('TravelEnquiry')->where('accountBookId', $actor->companyId)->where('id', $id)->update($values);
        } else {
            $id = (string) Str::uuid();
            $now = now();
            $reference = 'EN-'.$now->year.'-'.strtoupper(Str::random(8));
            DB::table('TravelEnquiry')->insert(['id' => $id, 'accountBookId' => $actor->companyId,
                'reference' => $reference, ...$values, 'created_by_id' => $actor->user->id, 'created_at' => $now->toDateString(), 'createdAt' => $now]);
        }

        return ['status' => 'SUCCEEDED', 'operation' => ! empty($input['enquiryId']) ? 'updated' : 'created', 'enquiryId' => $id,
            'reference' => $reference, 'customerName' => $input['customerName'], 'followUpAt' => $followUpAt?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function saveTraveller(AssistantActor $actor, array $input): array
    {
        $id = $input['travellerId'] ?? null;
        $values = ['name' => $input['travelerName'], 'email' => $input['customerEmail'] ?? null,
            'phone' => $input['customerPhone'] ?? null, 'notes' => $input['notes'] ?? null, 'updatedAt' => now()];
        if ($id) {
            DB::table('TravelCustomer')->where('accountBookId', $actor->companyId)->where('id', $id)->update($values);
        } else {
            $id = (string) Str::uuid();
            DB::table('TravelCustomer')->insert(['id' => $id, 'accountBookId' => $actor->companyId, ...$values, 'createdAt' => now()]);
        }

        return ['status' => 'SUCCEEDED', 'operation' => ! empty($input['travellerId']) ? 'updated' : 'created', 'travellerId' => $id,
            'travelerName' => $input['travelerName']];
    }

    /** @return list<array<string, mixed>> */
    private function duplicateMatches(string $action, AssistantActor $actor, array $input): array
    {
        return $this->duplicateRows($action, $actor, $input)->map(fn (object $row): array => [
            'recordId' => $row->id, 'name' => $row->name,
            'email' => $row->email ?? null, 'phone' => $row->phone ?? null,
            'recordType' => $row->recordType,
        ])->all();
    }

    /** @return list<string> */
    private function duplicateIds(string $action, AssistantActor $actor, array $input): array
    {
        return $this->duplicateRows($action, $actor, $input)->pluck('id')->all();
    }

    private function duplicateRows(string $action, AssistantActor $actor, array $input): Collection
    {
        $email = mb_strtolower(trim((string) ($input['customerEmail'] ?? '')));
        $phone = preg_replace('/\D+/', '', (string) ($input['customerPhone'] ?? ''));
        $name = mb_strtolower(trim((string) ($input[$action === 'travel.enquiry.save.v1' ? 'customerName' : 'travelerName'] ?? '')));
        if ($email === '' && $phone === '' && $name === '') {
            return collect();
        }

        $matches = collect();
        if ($action === 'travel.enquiry.save.v1') {
            $grammar = DB::connection()->getQueryGrammar();
            $customerNameColumn = $grammar->wrap('customerName');
            $matches = $matches->merge(DB::table('TravelEnquiry')->where('accountBookId', $actor->companyId)
                ->where(function ($query) use ($email, $phone, $name, $customerNameColumn): void {
                    if ($email !== '') {
                        $query->orWhereRaw('LOWER(email) = ?', [$email]);
                    }
                    if ($phone !== '') {
                        $query->orWhere('phone', 'like', '%'.substr($phone, -7).'%');
                    }
                    if ($name !== '') {
                        $query->orWhereRaw('LOWER('.$customerNameColumn.') = ?', [$name]);
                    }
                })->limit(20)->get(['id', 'customerName as name', 'email', 'phone'])->map(function (object $row): object {
                    $row->recordType = 'enquiry';

                    return $row;
                }));
        }
        $matches = $matches->merge(DB::table('TravelCustomer')->where('accountBookId', $actor->companyId)
            ->where(function ($query) use ($email, $phone, $name): void {
                if ($email !== '') {
                    $query->orWhereRaw('LOWER(email) = ?', [$email]);
                }
                if ($phone !== '') {
                    $query->orWhere('phone', 'like', '%'.substr($phone, -7).'%');
                }
                if ($name !== '') {
                    $query->orWhereRaw('LOWER(name) = ?', [$name]);
                }
            })->limit(20)->get(['id', 'name', 'email', 'phone'])->map(function (object $row): object {
                $row->recordType = 'traveller';

                return $row;
            }));

        return $matches->filter(function (object $row) use ($email, $phone, $name): bool {
            $rowEmail = mb_strtolower(trim((string) ($row->email ?? '')));
            $rowPhone = preg_replace('/\D+/', '', (string) ($row->phone ?? ''));
            $rowName = mb_strtolower(trim((string) ($row->name ?? '')));

            return ($email !== '' && $email === $rowEmail)
                || ($phone !== '' && $phone === $rowPhone)
                || ($name !== '' && $name === $rowName);
        })->unique(fn (object $row): string => $row->recordType.':'.$row->id)->take(10)->values();
    }

    private function companyUsers(AssistantActor $actor): Collection
    {
        $members = DB::table('AtlasCompanyMembership')->where('accountBookId', $actor->companyId)->where('active', true)->select('userId');

        return DB::table('User')->where('active', true)->where(function ($query) use ($actor, $members): void {
            $query->where('accountBookId', $actor->companyId)->orWhereIn('id', $members);
        })->get(['id', 'name']);
    }

    private function defaultFollowUpDate(): string
    {
        $date = CarbonImmutable::now('Asia/Kuala_Lumpur')->setTime(9, 0);
        if ($date->isPast()) {
            $date = $date->addDay();
        }
        while ($date->isWeekend()) {
            $date = $date->addDay();
        }

        return $date->toDateString();
    }

    /** @return array<string, mixed> */
    private function enquiryValues(object $row): array
    {
        return ['customerName' => $row->customerName, 'customerEmail' => $row->email, 'customerPhone' => $row->phone,
            'source' => $row->source, 'requestedDestination' => $row->requestedDestination,
            'requestedTravelDate' => $row->requestedTravelDate, 'travelers' => $row->travelers,
            'notes' => $row->notes, 'followUpDate' => $row->followUpAt ? CarbonImmutable::parse($row->followUpAt)->timezone('Asia/Kuala_Lumpur')->toDateString() : null,
            'status' => $row->status, 'assignedToUserId' => $row->assignedToUserId];
    }
}
