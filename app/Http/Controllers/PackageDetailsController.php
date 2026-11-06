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

class PackageDetailsController extends Controller
{
    public function show(Request $request, string $id): InertiaResponse
    {
        $package = $this->package($request, $id);

        return Inertia::render('Travel/PackageDetails', [
            'package' => $package,
            'days' => DB::table('TravelItineraryDay')->where('packageId', $id)->orderBy('dayNumber')->get(),
            'components' => DB::table('TravelPackageInvoiceComponent')->where('accountBookId', $package->accountBookId)
                ->where('packageId', $id)->orderBy('sortOrder')->get(),
            'canEditItinerary' => $request->attributes->get('atlas.role') !== 'VIEWER',
            'canEditSplit' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true),
        ]);
    }

    public function saveDay(Request $request, string $id): RedirectResponse
    {
        $this->authorizeItinerary($request);
        $package = $this->package($request, $id);
        $data = $request->validate([
            'dayId' => ['nullable', 'string'],
            'dayNumber' => ['required', 'integer', 'min:1', 'max:60'],
            'title' => ['required', 'string', 'max:160'], 'description' => ['required', 'string', 'max:10000'],
            'meals' => ['nullable', 'string', 'max:160'],
        ]);
        if ($data['dayNumber'] > $package->durationDays) {
            throw ValidationException::withMessages(['dayNumber' => 'Day number must fit the package duration.']);
        }
        DB::transaction(function () use ($id, $data): void {
            DB::table('TravelPackage')->where('id', $id)->lockForUpdate()->firstOrFail();
            $days = DB::table('TravelItineraryDay')->where('packageId', $id);
            $day = ! empty($data['dayId']) ? (clone $days)->where('id', $data['dayId'])->firstOrFail() : null;
            $expectedNumber = $day ? (int) $day->dayNumber : (int) (clone $days)->max('dayNumber') + 1;

            if ((int) $data['dayNumber'] !== $expectedNumber) {
                throw ValidationException::withMessages([
                    'dayNumber' => $day
                        ? 'The day number cannot be changed when editing an itinerary day.'
                        : 'Day numbers are assigned automatically. The next available day is '.$expectedNumber.'. Refresh the page and try again.',
                ]);
            }

            $values = [
                'title' => trim($data['title']), 'description' => trim($data['description']),
                'meals' => trim($data['meals'] ?? '') ?: null, 'updatedAt' => now(),
            ];
            if ($day) {
                (clone $days)->where('id', $day->id)->update($values);
            } else {
                DB::table('TravelItineraryDay')->insert([
                    'id' => (string) Str::uuid(), 'packageId' => $id,
                    'dayNumber' => $expectedNumber, ...$values, 'createdAt' => now(),
                ]);
            }
        });

        return back()->with('success', 'Itinerary day saved.');
    }

    public function deleteDay(Request $request, string $id, string $dayId): RedirectResponse
    {
        $this->authorizeItinerary($request);
        $this->package($request, $id);
        $count = DB::table('TravelItineraryDay')->where('packageId', $id)->where('id', $dayId)->delete();
        abort_unless($count, 404);

        return back()->with('success', 'Itinerary day removed.');
    }

    public function saveComponents(Request $request, string $id): RedirectResponse
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN'], true), 403);
        $package = $this->package($request, $id);
        $data = $request->validate([
            'components' => ['required', 'array', 'min:1', 'max:20'],
            'components.*.type' => ['required', Rule::in(['FLIGHT', 'LAND', 'VISA', 'INSURANCE', 'OTHER'])],
            'components.*.description' => ['required', 'string', 'min:2', 'max:200'],
            'components.*.unitListPrice' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
        ]);
        $sumCents = collect($data['components'])->sum(fn ($component) => (int) round((float) $component['unitListPrice'] * 100));
        if ($sumCents !== (int) round((float) $package->listPrice * 100)) {
            throw ValidationException::withMessages(['components' => 'The component total must equal the package regular price per traveller.']);
        }
        DB::transaction(function () use ($package, $id, $data): void {
            DB::table('TravelPackageInvoiceComponent')->where('accountBookId', $package->accountBookId)->where('packageId', $id)->delete();
            $now = now();
            foreach ($data['components'] as $index => $component) {
                DB::table('TravelPackageInvoiceComponent')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $package->accountBookId,
                    'packageId' => $id, 'type' => $component['type'], 'description' => trim($component['description']),
                    'unitListPrice' => $component['unitListPrice'], 'sortOrder' => $index + 1, 'createdAt' => $now, 'updatedAt' => $now]);
            }
        });

        return back()->with('success', 'Invoice component split saved.');
    }

    private function package(Request $request, string $id): object
    {
        return RecordAccess::table($request, 'TravelPackage')->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('id', $id)
            ->selectSub(DB::table('User')->select('name')->whereColumn('User.id', 'TravelPackage.created_by_id'), 'createdBy')
            ->addSelect(['id', 'accountBookId', 'code', 'name', 'durationDays', 'listPrice', 'currency', 'created_by_id', 'created_at'])->firstOrFail();
    }

    private function authorizeItinerary(Request $request): void
    {
        abort_if($request->attributes->get('atlas.role') === 'VIEWER', 403);
    }
}
