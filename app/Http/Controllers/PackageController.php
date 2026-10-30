<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            'createdAt' => $now, 'updatedAt' => $now,
        ]);

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'packages'])->with('success', 'Package created.');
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
        return DB::table('TravelPackage')->where('id', $id)->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->firstOrFail(['id', 'accountBookId', 'code', 'name', 'destination', 'region', 'durationDays', 'durationNights', 'listPrice',
                'childWithBedListPrice', 'childWithoutBedListPrice', 'infantListPrice', 'singleListPrice', 'promoPrice', 'defaultMinPax',
                'defaultMaxPax', 'commissionType', 'commissionValue', 'commissionUnit', 'active']);
    }

    private function validatedData(Request $request, ?string $id = null): array
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $request->merge([
            'code' => strtoupper(trim((string) $request->input('code'))),
            'name' => trim((string) $request->input('name')),
            'destination' => trim((string) $request->input('destination')),
        ]);
        $data = $request->validate([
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
        ]);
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
