<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Validation\ValidationException;

final class AssistantTravelPackageActions
{
    private const PACKAGE_FIELDS = [
        'code', 'name', 'destination', 'region', 'durationDays', 'durationNights', 'listPrice', 'promoPrice',
        'defaultMinPax', 'defaultMaxPax', 'commissionType', 'commissionValue', 'commissionUnit',
        'benefits', 'exclusions', 'specialRequirements', 'route',
    ];

    private const REQUIRED_FIELDS = [
        'code', 'name', 'destination', 'durationDays', 'durationNights', 'listPrice', 'commissionType', 'commissionValue', 'commissionUnit',
    ];

    public function authorize(string $name, AssistantActor $actor): void
    {
        if ($name === 'package.itinerary.save.v1') {
            abort_unless($actor->allowsPermission('travel.packages.view'), 403);
            abort_unless($actor->role !== 'VIEWER', 403);

            return;
        }
        abort_unless($actor->allowsPermission('travel.packages.manage'), 403);
        abort_unless(in_array($actor->role, ['OWNER', 'ADMIN'], true), 403);
        abort_unless(in_array($name, ['package.create.v1', 'package.update.v1'], true), 404);
    }

    /** @return array<string, mixed> */
    public function validate(string $name, AssistantActor $actor, array $arguments): array
    {
        if ($name === 'package.itinerary.save.v1') {
            return $this->validateItinerary($actor, $arguments);
        }
        $arguments = array_intersect_key($arguments, array_flip([...self::PACKAGE_FIELDS, 'packageName', 'packageId']));
        if (isset($arguments['packageName']) && ! isset($arguments['name'])) {
            $arguments['name'] = $arguments['packageName'];
        }
        unset($arguments['packageName']);

        $package = null;
        $candidateSelections = [];
        if ($name === 'package.update.v1') {
            [$package, $candidateSelections] = $this->resolvePackage($actor, $arguments);
            if (! $package) {
                $arguments['_missing_fields'] = ['packageName'];
                $arguments['_candidate_selections'] = $candidateSelections;

                return $arguments;
            }
            $arguments['packageId'] = $package->id;
            $arguments = [...$this->packageValues($package), ...$arguments];
        }

        $missing = [];
        foreach (self::REQUIRED_FIELDS as $field) {
            if (! array_key_exists($field, $arguments) || $arguments[$field] === null || trim((string) $arguments[$field]) === '') {
                $missing[] = $field;
            }
        }

        if ($missing !== []) {
            $arguments['_missing_fields'] = $missing;

            return $arguments;
        }

        $arguments['code'] = strtoupper(trim((string) $arguments['code']));
        $arguments['name'] = trim((string) $arguments['name']);
        $arguments['destination'] = trim((string) $arguments['destination']);
        $validation = validator($arguments, [
            'packageId' => ['nullable', 'uuid'],
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'destination' => ['required', 'string', 'min:2', 'max:160'],
            'region' => ['nullable', 'string', 'max:100'],
            'durationDays' => ['required', 'integer', 'between:1,60'],
            'durationNights' => ['required', 'integer', 'between:0,59'],
            'listPrice' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'promoPrice' => ['nullable', 'numeric', 'min:0', 'lte:listPrice'],
            'defaultMinPax' => ['nullable', 'integer', 'between:1,10000'],
            'defaultMaxPax' => ['nullable', 'integer', 'between:1,10000'],
            'commissionType' => ['required', 'in:PERCENT,FIXED'],
            'commissionValue' => ['required', 'numeric', 'min:0', 'max:999999'],
            'commissionUnit' => ['required', 'in:PER_TRAVELER,PER_BOOKING'],
            'benefits' => ['nullable', 'string', 'max:6000'], 'exclusions' => ['nullable', 'string', 'max:6000'],
            'specialRequirements' => ['nullable', 'string', 'max:4000'], 'route' => ['nullable', 'string', 'max:4000'],
        ], [
            'promoPrice.lte' => 'Promotion price cannot be higher than the regular price.',
        ])->validate();

        if (isset($validation['defaultMinPax'], $validation['defaultMaxPax']) && $validation['defaultMaxPax'] < $validation['defaultMinPax']) {
            throw ValidationException::withMessages(['defaultMaxPax' => 'Maximum passengers cannot be lower than the minimum.']);
        }
        $duplicateCode = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)
            ->whereRaw('UPPER(code) = ?', [$validation['code']])
            ->when($package, fn ($query) => $query->where('id', '<>', $package->id))->exists();
        if ($duplicateCode) {
            throw ValidationException::withMessages(['code' => 'This package code already exists in your company. Choose a different code.']);
        }

        return [
            ...$validation,
            'name' => trim($validation['name']),
            'destination' => trim($validation['destination']),
            'region' => isset($validation['region']) ? trim($validation['region']) : null,
            'promoPrice' => $validation['promoPrice'] ?? null,
            'defaultMinPax' => $validation['defaultMinPax'] ?? null,
            'defaultMaxPax' => $validation['defaultMaxPax'] ?? null,
            'benefits' => isset($validation['benefits']) ? trim($validation['benefits']) : null,
            'exclusions' => isset($validation['exclusions']) ? trim($validation['exclusions']) : null,
            'specialRequirements' => isset($validation['specialRequirements']) ? trim($validation['specialRequirements']) : null,
            'route' => isset($validation['route']) ? trim($validation['route']) : null,
            '_missing_fields' => [],
        ];
    }

    /** @return array<string, mixed> */
    public function preview(string $name, array $arguments): array
    {
        if ($name === 'package.itinerary.save.v1') {
            return [
                'title' => isset($arguments['dayId']) ? 'Update itinerary day' : 'Add itinerary day',
                'summary' => ($arguments['packageName'] ?? 'The selected package').': day '.($arguments['dayNumber'] ?? '?').' · '.($arguments['itineraryTitle'] ?? 'Itinerary details'),
                'itinerary' => ['dayNumber' => $arguments['dayNumber'] ?? null, 'title' => $arguments['itineraryTitle'] ?? null,
                    'description' => $arguments['itineraryDescription'] ?? null, 'meals' => $arguments['meals'] ?? null],
                'side_effects' => ['Save itinerary details only after an authorized user approves this proposal.'],
            ];
        }
        $title = $name === 'package.create.v1' ? 'Create travel package' : 'Update travel package';
        if (($arguments['_missing_fields'] ?? []) !== []) {
            return ['title' => $title.' details needed', 'summary' => 'Complete the package details before this change can be reviewed.'];
        }

        return [
            'title' => $title,
            'summary' => sprintf('%s for %s: %d days / %d nights at RM %s per traveler.',
                $name === 'package.create.v1' ? 'Prepare a new package' : 'Update the package',
                $arguments['destination'], $arguments['durationDays'], $arguments['durationNights'], number_format((float) $arguments['listPrice'], 2)),
            'package' => [
                'code' => $arguments['code'], 'name' => $arguments['name'], 'destination' => $arguments['destination'],
                'duration' => $arguments['durationDays'].' days / '.$arguments['durationNights'].' nights',
                'regularPrice' => (float) $arguments['listPrice'], 'promotionPrice' => $arguments['promoPrice'],
                'commissionType' => $arguments['commissionType'], 'commissionValue' => (float) $arguments['commissionValue'],
                'commissionUnit' => $arguments['commissionUnit'],
            ],
            'side_effects' => ['Save the package only after an authorized user approves this proposal.'],
        ];
    }

    /** @return array<string, mixed> */
    public function fingerprint(string $name, AssistantActor $actor, array $arguments): array
    {
        if ($name === 'package.itinerary.save.v1') {
            $package = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('id', $arguments['packageId'] ?? '')->first();
            $day = ! empty($arguments['dayId']) ? DB::table('TravelItineraryDay')->where('packageId', $package->id ?? '')
                ->where('id', $arguments['dayId'])->first() : null;

            return ['action' => $name, 'package_id' => $package->id ?? null,
                'package_hash' => $package ? hash('sha256', json_encode((array) $package)) : null,
                'day_id' => $day->id ?? null, 'day_hash' => $day ? hash('sha256', json_encode((array) $day)) : null,
                'next_day_number' => $day ? null : (int) DB::table('TravelItineraryDay')->where('packageId', $package->id ?? '')->max('dayNumber') + 1];
        }
        if ($name === 'package.create.v1') {
            return ['action' => $name, 'existing_code_id' => DB::table('TravelPackage')->where('accountBookId', $actor->companyId)
                ->whereRaw('UPPER(code) = ?', [strtoupper((string) ($arguments['code'] ?? ''))])->value('id')];
        }

        $row = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('id', $arguments['packageId'] ?? '')->first();

        return ['action' => $name, 'target_id' => $row->id ?? null, 'target_hash' => $row ? hash('sha256', json_encode((array) $row)) : null];
    }

    /** @return array<string, mixed> */
    public function execute(string $name, AssistantActor $actor, array $arguments): array
    {
        if ($name === 'package.itinerary.save.v1') {
            return $this->executeItinerary($actor, $arguments);
        }
        $validated = $this->validate($name, $actor, $arguments);
        if (($validated['_missing_fields'] ?? []) !== []) {
            throw ValidationException::withMessages(['package' => 'Complete the required package details before approval.']);
        }
        $values = array_intersect_key($validated, array_flip(self::PACKAGE_FIELDS));
        $now = now();

        if ($name === 'package.create.v1') {
            if (DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('code', $values['code'])->exists()) {
                throw ValidationException::withMessages(['code' => 'This package code already exists. Review the current package list.']);
            }
            $id = (string) Str::uuid();
            DB::table('TravelPackage')->insert([
                'id' => $id, 'accountBookId' => $actor->companyId, ...$values, 'currency' => 'MYR', 'active' => true,
                'created_by_id' => $actor->user->id, 'created_at' => $now->toDateString(), 'createdAt' => $now, 'updatedAt' => $now,
            ]);

            return ['status' => 'SUCCEEDED', 'message' => 'Travel package created.', 'packageId' => $id, 'code' => $values['code'], 'name' => $values['name']];
        }

        DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('id', $validated['packageId'])
            ->update([...$values, 'updatedAt' => $now]);

        return ['status' => 'SUCCEEDED', 'message' => 'Travel package updated.', 'packageId' => $validated['packageId'], 'code' => $values['code'], 'name' => $values['name']];
    }

    /** @return array{0: ?object, 1: list<array<string, mixed>>} */
    private function resolvePackage(AssistantActor $actor, array $arguments): array
    {
        if (! empty($arguments['packageId'])) {
            $row = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('id', $arguments['packageId'])->first();

            return [$row, []];
        }

        $name = trim((string) ($arguments['name'] ?? ''));
        if ($name === '') {
            return [null, []];
        }
        $rows = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->limit(3)->get(['id', 'code', 'name', 'destination']);
        if ($rows->count() !== 1) {
            return [null, $rows->map(fn ($row): array => ['packageId' => $row->id, 'code' => $row->code, 'name' => $row->name, 'destination' => $row->destination])->all()];
        }

        return [DB::table('TravelPackage')->where('id', $rows->first()->id)->first(), []];
    }

    /** @return array<string, mixed> */
    private function packageValues(object $package): array
    {
        return array_intersect_key((array) $package, array_flip(self::PACKAGE_FIELDS));
    }

    /** @return array<string, mixed> */
    private function validateItinerary(AssistantActor $actor, array $arguments): array
    {
        $allowed = ['packageId', 'packageName', 'dayId', 'dayNumber', 'itineraryTitle', 'itineraryDescription', 'meals'];
        $arguments = array_intersect_key($arguments, array_flip($allowed));
        $package = null;
        if (! empty($arguments['packageId'])) {
            $package = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('id', $arguments['packageId'])->first();
        } elseif (trim((string) ($arguments['packageName'] ?? '')) !== '') {
            $packages = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $arguments['packageName']))])->limit(3)->get(['id', 'name', 'destination']);
            if ($packages->count() === 1) {
                $package = DB::table('TravelPackage')->where('id', $packages->first()->id)->first();
            } else {
                $arguments['_missing_fields'] = ['packageName'];
                $arguments['_candidate_selections'] = $packages->map(fn ($row): array => ['packageId' => $row->id, 'packageName' => $row->name, 'destination' => $row->destination])->all();

                return $arguments;
            }
        }
        if (! $package) {
            $arguments['_missing_fields'] = ['packageName'];

            return $arguments;
        }
        $arguments['packageId'] = $package->id;
        $arguments['packageName'] = $package->name;
        $day = null;
        if (! empty($arguments['dayId'])) {
            $day = DB::table('TravelItineraryDay')->where('packageId', $package->id)->where('id', $arguments['dayId'])->first();
        } elseif (! empty($arguments['dayNumber'])) {
            $day = DB::table('TravelItineraryDay')->where('packageId', $package->id)->where('dayNumber', $arguments['dayNumber'])->first();
        }
        if (! empty($arguments['dayId']) && ! $day) {
            $arguments['_missing_fields'] = ['itineraryDay'];

            return $arguments;
        }
        if ($day) {
            if (isset($arguments['dayNumber']) && (int) $arguments['dayNumber'] !== (int) $day->dayNumber) {
                throw ValidationException::withMessages(['dayNumber' => 'The day number cannot change when editing an itinerary day.']);
            }
            $arguments['dayId'] = $day->id;
            $arguments['dayNumber'] = (int) $day->dayNumber;
            $arguments['itineraryTitle'] = $arguments['itineraryTitle'] ?? $day->title;
            $arguments['itineraryDescription'] = $arguments['itineraryDescription'] ?? $day->description;
            $arguments['meals'] = $arguments['meals'] ?? $day->meals;
        } else {
            $nextDayNumber = (int) DB::table('TravelItineraryDay')->where('packageId', $package->id)->max('dayNumber') + 1;
            if (isset($arguments['dayNumber']) && (int) $arguments['dayNumber'] !== $nextDayNumber) {
                throw ValidationException::withMessages(['dayNumber' => 'The next itinerary day number is '.$nextDayNumber.'.']);
            }
            $arguments['dayNumber'] = $nextDayNumber;
            if ($nextDayNumber > (int) $package->durationDays) {
                throw ValidationException::withMessages(['dayNumber' => 'This package already has an itinerary for every day in its duration.']);
            }
        }

        $arguments = validator($arguments, [
            'packageId' => ['required', 'uuid'], 'packageName' => ['required', 'string', 'max:120'],
            'dayId' => ['nullable', 'uuid'], 'dayNumber' => ['required', 'integer', 'min:1', 'max:60'],
            'itineraryTitle' => ['required', 'string', 'max:160'], 'itineraryDescription' => ['required', 'string', 'max:10000'],
            'meals' => ['nullable', 'string', 'max:160'],
        ])->validate();
        $arguments['itineraryTitle'] = trim($arguments['itineraryTitle']);
        $arguments['itineraryDescription'] = trim($arguments['itineraryDescription']);
        $arguments['meals'] = trim((string) ($arguments['meals'] ?? '')) ?: null;
        $arguments['_missing_fields'] = [];

        return $arguments;
    }

    /** @return array<string, mixed> */
    private function executeItinerary(AssistantActor $actor, array $arguments): array
    {
        $validated = $this->validateItinerary($actor, $arguments);
        if (($validated['_missing_fields'] ?? []) !== []) {
            throw ValidationException::withMessages(['packageName' => 'Choose one package before saving itinerary details.']);
        }
        $result = DB::transaction(function () use ($actor, $validated): array {
            $package = DB::table('TravelPackage')->where('accountBookId', $actor->companyId)->where('id', $validated['packageId'])->lockForUpdate()->first();
            abort_unless($package, 404);
            $values = ['title' => $validated['itineraryTitle'], 'description' => $validated['itineraryDescription'],
                'meals' => $validated['meals'], 'updatedAt' => now()];
            if (! empty($validated['dayId'])) {
                $count = DB::table('TravelItineraryDay')->where('packageId', $package->id)->where('id', $validated['dayId'])->update($values);
                abort_unless($count > 0, 409, 'The itinerary day changed. Review the latest itinerary and try again.');

                return ['dayId' => $validated['dayId'], 'dayNumber' => $validated['dayNumber'], 'operation' => 'updated'];
            }
            $nextDayNumber = (int) DB::table('TravelItineraryDay')->where('packageId', $package->id)->max('dayNumber') + 1;
            abort_unless($nextDayNumber === (int) $validated['dayNumber'] && $nextDayNumber <= (int) $package->durationDays, 409,
                'The itinerary changed or its duration is full. Review the latest package details.');
            $dayId = (string) Str::uuid();
            DB::table('TravelItineraryDay')->insert(['id' => $dayId, 'packageId' => $package->id,
                'dayNumber' => $nextDayNumber, ...$values, 'createdAt' => now()]);

            return ['dayId' => $dayId, 'dayNumber' => $nextDayNumber, 'operation' => 'created'];
        });

        return ['status' => 'SUCCEEDED', 'message' => 'Package itinerary saved.', 'packageId' => $validated['packageId'],
            'packageName' => $validated['packageName'], ...$result];
    }
}
