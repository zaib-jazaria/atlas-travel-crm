<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class PackageController extends Controller
{
    public function create(Request $request): InertiaResponse
    {
        $this->authorizeWrite($request);

        return Inertia::render('Travel/PackageForm', ['package' => null]);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        $this->authorizeWrite($request);

        return Inertia::render('Travel/PackageForm', ['package' => $this->findPackage($request, $id)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeWrite($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $this->validatedData($request);
        $now = now();

        DB::table('TravelPackage')->insert([
            'id' => (string) Str::uuid(), 'accountBookId' => $companyId, ...$data,
            'currency' => 'MYR', 'active' => true,
            'created_by_id' => $request->user()->id, 'created_at' => $now->toDateString(), 'createdAt' => $now, 'updatedAt' => $now,
        ]);

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'packages'])->with('success', 'Package created.');
    }

    public function import(Request $request): RedirectResponse
    {
        $this->authorizeWrite($request);
        $request->validate(['rows' => ['required', 'array', 'min:1', 'max:500'], 'rows.*' => ['required', 'array']]);
        if (! array_is_list($request->input('rows'))) {
            throw ValidationException::withMessages(['rows' => 'Provide packages as a list of rows.']);
        }

        $companyId = $request->attributes->get('atlas.company')->id;
        $now = now();
        $packages = [];
        $errors = [];
        $seenCodes = [];
        $seenNames = [];
        foreach ($request->input('rows') as $index => $row) {
            try {
                foreach (['commissionType' => ['percentage' => 'PERCENT', 'fixed amount' => 'FIXED'], 'commissionUnit' => ['per traveller' => 'PER_TRAVELER', 'per booking' => 'PER_BOOKING']] as $field => $labels) {
                    if (isset($row[$field]) && is_string($row[$field])) {
                        $label = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $row[$field])));
                        $row[$field] = $labels[$label] ?? $row[$field];
                    }
                }
                $data = $this->validatedData($request, null, $row);
                $nameKey = mb_strtolower(preg_replace('/\s+/u', ' ', $data['name']));
                $duplicateMessages = [];
                if (isset($seenCodes[$data['code']])) {
                    $earlierRow = $seenCodes[$data['code']] + 1;
                    $duplicateMessages['code'] = "Package code is repeated in record {$earlierRow}.";
                }
                if (isset($seenNames[$nameKey])) {
                    $earlierRow = $seenNames[$nameKey] + 1;
                    $duplicateMessages['name'] = "Package name is repeated in record {$earlierRow}.";
                }
                if ($duplicateMessages !== []) {
                    throw ValidationException::withMessages($duplicateMessages);
                }

                $seenCodes[$data['code']] = $index;
                $seenNames[$nameKey] = $index;
                $packages[] = ['id' => (string) Str::uuid(), 'accountBookId' => $companyId, ...$data,
                    'currency' => 'MYR', 'active' => true, 'created_by_id' => $request->user()->id, 'created_at' => $now->toDateString(), 'createdAt' => $now, 'updatedAt' => $now];
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    $errors["rows.{$index}.{$field}"] = array_map(fn (string $message): string => 'Row '.($index + 1).': '.$message, $messages);
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        DB::transaction(fn () => DB::table('TravelPackage')->insert($packages));

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'packages'])
            ->with('success', count($packages).' packages imported.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorizeWrite($request);
        $this->findPackage($request, $id);
        $data = $this->validatedData($request, $id);
        DB::table('TravelPackage')->where('id', $id)->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->update([...$data, 'updatedAt' => now()]);

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'packages'])->with('success', 'Package updated.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $this->authorizeWrite($request);
        $this->findPackage($request, $id);
        DB::table('TravelPackage')->where('id', $id)->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->update(['active' => false, 'updatedAt' => now()]);

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'packages'])->with('success', 'Package archived.');
    }

    private function authorizeWrite(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
    }

    private function findPackage(Request $request, string $id): object
    {
        return RecordAccess::table($request, 'TravelPackage')->where('id', $id)->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->selectSub(DB::table('User')->select('name')->whereColumn('User.id', 'TravelPackage.created_by_id'), 'createdBy')
            ->addSelect(['id', 'accountBookId', 'code', 'name', 'destination', 'region', 'durationDays', 'durationNights', 'listPrice',
                'childWithBedListPrice', 'childWithoutBedListPrice', 'infantListPrice', 'singleListPrice', 'promoPrice', 'defaultMinPax',
                'defaultMaxPax', 'commissionType', 'commissionValue', 'commissionUnit', 'active', 'created_by_id', 'created_at'])->firstOrFail();
    }

    private function validatedData(Request $request, ?string $id = null, ?array $input = null): array
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $input ??= $request->all();
        $input['code'] = strtoupper(trim((string) ($input['code'] ?? '')));
        $input['name'] = trim((string) ($input['name'] ?? ''));
        $input['destination'] = trim((string) ($input['destination'] ?? ''));
        $data = Validator::make($input, [
            'code' => ['required', 'string', 'max:32', Rule::unique('TravelPackage', 'code')->where('accountBookId', $companyId)->ignore($id)],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'destination' => ['required', 'string', 'min:2', 'max:160'],
            'region' => ['nullable', 'string', 'max:100'],
            'durationDays' => ['required', 'integer', 'between:1,60'],
            'durationNights' => ['required', 'integer', 'between:0,59'],
            'listPrice' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'childWithBedListPrice' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'childWithoutBedListPrice' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'infantListPrice' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'singleListPrice' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'promoPrice' => ['nullable', 'numeric', 'min:0', 'lte:listPrice'],
            'defaultMinPax' => ['nullable', 'integer', 'between:1,10000'],
            'defaultMaxPax' => ['nullable', 'integer', 'between:1,10000'],
            'commissionType' => ['required', Rule::in(['PERCENT', 'FIXED'])],
            'commissionValue' => ['required', 'numeric', 'min:0', 'max:999999'],
            'commissionUnit' => ['required', Rule::in(['PER_TRAVELER', 'PER_BOOKING'])],
        ], [
            'code.required' => 'Enter a package code.',
            'code.unique' => 'This package code already exists in your company. Please choose a different code.',
            'name.required' => 'Enter a package name.',
            'destination.required' => 'Enter a destination.',
            'listPrice.required' => 'Enter the regular price.',
            'durationDays.integer' => 'Enter a whole number of days.',
            'durationNights.integer' => 'Enter a whole number of nights.',
            'defaultMinPax.integer' => 'Enter a whole number for minimum passengers.',
            'defaultMaxPax.integer' => 'Enter a whole number for maximum passengers.',
            'listPrice.numeric' => 'Enter a valid number for the adult list price.',
            'childWithBedListPrice.numeric' => 'Enter a valid number for the child with bed list price.',
            'childWithoutBedListPrice.numeric' => 'Enter a valid number for the child without bed list price.',
            'infantListPrice.numeric' => 'Enter a valid number for the infant list price.',
            'singleListPrice.numeric' => 'Enter a valid number for the single list price.',
            'promoPrice.numeric' => 'Enter a valid number for the adult promotion price.',
            'commissionValue.numeric' => 'Enter a valid number for the commission value.',
            'commissionType.in' => 'Choose Percentage or Fixed amount.',
            'commissionUnit.in' => 'Choose Per traveller or Per booking.',
            'promoPrice.lte' => 'Promotion price cannot be higher than the regular price.',
        ], [
            'code' => 'package code',
            'name' => 'package name',
            'durationDays' => 'number of days',
            'durationNights' => 'number of nights',
            'listPrice' => 'regular price',
            'promoPrice' => 'promotion price',
            'defaultMinPax' => 'minimum passengers',
            'defaultMaxPax' => 'maximum passengers',
            'commissionType' => 'commission type',
            'commissionValue' => 'commission value',
            'commissionUnit' => 'commission applies',
        ])->validate();
        if (isset($data['defaultMinPax'], $data['defaultMaxPax']) && $data['defaultMaxPax'] < $data['defaultMinPax']) {
            throw ValidationException::withMessages(['defaultMaxPax' => 'Maximum passengers cannot be lower than the minimum.']);
        }

        return [
            ...$data,
            'name' => trim($data['name']),
            'destination' => trim($data['destination']),
            'region' => isset($data['region']) ? trim($data['region']) : null,
            'childWithBedListPrice' => $data['childWithBedListPrice'] ?? $data['listPrice'],
            'childWithoutBedListPrice' => $data['childWithoutBedListPrice'] ?? $data['listPrice'],
            'infantListPrice' => $data['infantListPrice'] ?? $data['listPrice'],
            'singleListPrice' => $data['singleListPrice'] ?? $data['listPrice'],
            'promoPrice' => $data['promoPrice'] ?? null,
            'defaultMinPax' => $data['defaultMinPax'] ?? null,
            'defaultMaxPax' => $data['defaultMaxPax'] ?? null,
        ];
    }
}
