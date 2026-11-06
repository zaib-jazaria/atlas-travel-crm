<?php

namespace App\Http\Controllers;

use App\Support\RecordAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class DepartureController extends Controller
{
    public function create(Request $request): InertiaResponse
    {
        $this->authorizeWrite($request);

        return Inertia::render('Travel/DepartureForm', ['departure' => null, 'packages' => $this->packages($request)]);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        $this->authorizeWrite($request);

        return Inertia::render('Travel/DepartureForm', ['departure' => $this->findDeparture($request, $id), 'packages' => $this->packages($request)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeWrite($request);
        $data = $this->validatedData($request);
        $now = now();
        DB::table('TravelDeparture')->insert([
            'id' => (string) Str::uuid(), 'accountBookId' => $request->attributes->get('atlas.company')->id,
            ...$data, 'created_by_id' => $request->user()->id, 'created_at' => $now->toDateString(), 'createdAt' => $now, 'updatedAt' => $now,
        ]);

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'departures'])->with('success', 'Departure created.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorizeWrite($request);
        $this->findDeparture($request, $id);
        $data = $this->validatedData($request);
        DB::table('TravelDeparture')->where('id', $id)->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->update([...$data, 'updatedAt' => now()]);

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'departures'])->with('success', 'Departure updated.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $this->authorizeWrite($request);
        $this->findDeparture($request, $id);
        $companyId = $request->attributes->get('atlas.company')->id;
        foreach (['TravelBooking', 'TourSupplierBillMatch', 'TourAllotment', 'TourCostSheet'] as $table) {
            if (DB::table($table)->where('accountBookId', $companyId)->where('departureId', $id)->exists()) {
                throw ValidationException::withMessages(['departure' => 'This departure has bookings, commitments or costing history. Cancel it instead.']);
            }
        }
        DB::table('TravelDeparture')->where('id', $id)->where('accountBookId', $companyId)->delete();

        return redirect()->route('resources.index', ['module' => 'travel', 'resource' => 'departures'])->with('success', 'Departure deleted.');
    }

    private function authorizeWrite(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
    }

    private function findDeparture(Request $request, string $id): object
    {
        return RecordAccess::table($request, 'TravelDeparture')->where('id', $id)->where('accountBookId', $request->attributes->get('atlas.company')->id)->select('TravelDeparture.*')->selectSub(
            DB::table('User')->select('name')->whereColumn('User.id', 'TravelDeparture.created_by_id'), 'createdBy',
        )->firstOrFail();
    }

    private function packages(Request $request): array
    {
        return RecordAccess::table($request, 'TravelPackage')->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('active', true)->orderBy('name')->get(['id', 'name', 'code'])->all();
    }

    private function validatedData(Request $request): array
    {
        $data = $request->validate([
            'packageId' => ['required', 'uuid'],
            'departureDate' => ['required', 'date_format:Y-m-d'],
            'returnDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:departureDate'],
            'minimumPax' => ['required', 'integer', 'between:1,10000'],
            'maximumPax' => ['nullable', 'integer', 'between:1,10000'],
            'status' => ['required', Rule::in(['PLANNED', 'OPEN', 'FULL', 'CANCELLED', 'COMPLETED'])],
            'instructions' => ['nullable', 'string', 'max:4000'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;
        if (! RecordAccess::table($request, 'TravelPackage')->where('id', $data['packageId'])->where('accountBookId', $companyId)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['packageId' => 'Choose an active package in this company.']);
        }
        if (isset($data['maximumPax']) && $data['maximumPax'] < $data['minimumPax']) {
            throw ValidationException::withMessages(['maximumPax' => 'Maximum passengers cannot be lower than the minimum.']);
        }

        return [...$data, 'maximumPax' => $data['maximumPax'] ?? null, 'instructions' => $data['instructions'] ?? null];
    }
}
