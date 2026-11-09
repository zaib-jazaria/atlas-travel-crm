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

class TourOperationsController extends Controller
{
    public function show(Request $request, string $id): InertiaResponse
    {
        $departure = $this->departure($request, $id);
        $companyId = $request->attributes->get('atlas.company')->id;
        $sheet = DB::table('TourCostSheet')->where('accountBookId', $companyId)->where('departureId', $id)->first();
        $package = DB::table('TravelPackage')->where('accountBookId', $companyId)->where('id', $departure->packageId)->first(['name', 'destination']);
        $confirmed = DB::table('TravelBooking')->where('accountBookId', $companyId)->where('departureId', $id)->where('status', 'CONFIRMED')
            ->selectRaw('COALESCE(SUM(travelers), 0) as pax, COALESCE(SUM(total), 0) as revenue')->first();

        return Inertia::render('Travel/TourOperations', [
            'departure' => $departure, 'package' => $package, 'sheet' => $sheet,
            'components' => $sheet ? DB::table('TourCostComponent')->where('costSheetId', $sheet->id)->orderBy('createdAt')->get() : [],
            'allotments' => DB::table('TourAllotment')->where('accountBookId', $companyId)->where('departureId', $id)
                ->orderBy('releaseDeadlineDate')->get(),
            'supplierBills' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)
                ? DB::table('SupplierInvoice')->where('accountBookId', $companyId)->where('status', '!=', 'VOID')
                    ->orderByDesc('date')->limit(300)->get(['id', 'number', 'currency', 'total', 'status']) : [],
            'supplierMatches' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true)
                ? DB::table('TourSupplierBillMatch as matches')->join('SupplierInvoice as bill', function ($join): void {
                    $join->on('bill.id', '=', 'matches.supplierInvoiceId')->on('bill.accountBookId', '=', 'matches.accountBookId');
                })
                    ->where('matches.accountBookId', $companyId)->where('bill.accountBookId', $companyId)
                    ->where('matches.departureId', $id)->orderByDesc('matches.createdAt')
                    ->get(['matches.id', 'matches.componentId', 'matches.supplierInvoiceId', 'matches.amountOriginal', 'matches.fxRate', 'matches.amountMyr', 'bill.number', 'bill.currency']) : [],
            'confirmed' => $confirmed,
            'canManage' => in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true),
        ]);
    }

    public function saveSheet(Request $request, string $id): RedirectResponse
    {
        $this->authorizeManage($request);
        $this->departure($request, $id);
        $data = $request->validate(['sellingCurrency' => ['required', 'alpha', 'size:3'], 'notes' => ['nullable', 'string', 'max:5000']]);
        $companyId = $request->attributes->get('atlas.company')->id;
        $now = now();
        DB::table('TourCostSheet')->upsert([['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
            'departureId' => $id, 'sellingCurrency' => strtoupper($data['sellingCurrency']), 'notes' => trim($data['notes'] ?? '') ?: null,
            'createdAt' => $now, 'updatedAt' => $now]], ['departureId'], ['sellingCurrency', 'notes', 'updatedAt']);

        return back()->with('success', 'Cost sheet saved.');
    }

    public function saveComponent(Request $request, string $id, ?string $componentId = null): RedirectResponse
    {
        $this->authorizeManage($request);
        $this->departure($request, $id);
        $data = $request->validate([
            'type' => ['required', Rule::in(['AIR', 'LAND', 'HOTEL', 'TRANSPORT', 'TIPPING', 'VISA', 'INSURANCE', 'MEALS', 'ACTIVITIES', 'OTHER'])],
            'name' => ['required', 'string', 'max:160'], 'supplierName' => ['nullable', 'string', 'max:160'],
            'costBasis' => ['required', Rule::in(['FIXED', 'PER_PAX'])], 'quantity' => ['required', 'numeric', 'gt:0'],
            'originalCurrency' => ['required', 'alpha', 'size:3'], 'unitCostOriginal' => ['required', 'numeric', 'min:0'],
            'lockedFxRate' => ['required', 'numeric', 'gt:0'], 'currentFxRate' => ['nullable', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($companyId, $id, $componentId, $data): void {
            $sheet = DB::table('TourCostSheet')->where('accountBookId', $companyId)->where('departureId', $id)->lockForUpdate()->first();
            if (! $sheet) {
                $sheetId = (string) Str::uuid();
                DB::table('TourCostSheet')->insert(['id' => $sheetId, 'accountBookId' => $companyId, 'departureId' => $id,
                    'sellingCurrency' => 'MYR', 'createdAt' => now(), 'updatedAt' => now()]);
            } else {
                $sheetId = $sheet->id;
            }
            $values = [...$data, 'name' => trim($data['name']), 'supplierName' => trim($data['supplierName'] ?? '') ?: null,
                'originalCurrency' => strtoupper($data['originalCurrency']), 'currentFxRate' => $data['currentFxRate'] ?? null,
                'fxCheckedAt' => isset($data['currentFxRate']) ? now() : null, 'notes' => trim($data['notes'] ?? '') ?: null,
                'updatedAt' => now()];
            if ($componentId) {
                $count = DB::table('TourCostComponent')->where('costSheetId', $sheetId)->where('id', $componentId)->update($values);
                abort_unless($count, 404);
            } else {
                DB::table('TourCostComponent')->insert(['id' => (string) Str::uuid(), 'costSheetId' => $sheetId, ...$values, 'createdAt' => now()]);
            }
        });

        return back()->with('success', 'Cost component saved.');
    }

    public function deleteComponent(Request $request, string $id, string $componentId): RedirectResponse
    {
        $this->authorizeManage($request);
        $this->departure($request, $id);
        $companyId = $request->attributes->get('atlas.company')->id;
        $component = DB::table('TourCostComponent as component')->join('TourCostSheet as sheet', 'sheet.id', '=', 'component.costSheetId')
            ->where('sheet.accountBookId', $companyId)->where('sheet.departureId', $id)->where('component.id', $componentId)->first(['component.id']);
        abort_unless($component, 404);
        if (DB::table('TourSupplierBillMatch')->where('accountBookId', $companyId)->where('componentId', $componentId)->exists()) {
            throw ValidationException::withMessages(['component' => 'This cost is matched to a supplier bill. Remove the match first.']);
        }
        DB::table('TourCostComponent')->where('id', $componentId)->delete();

        return back()->with('success', 'Cost component removed.');
    }

    public function saveAllotment(Request $request, string $id, ?string $allotmentId = null): RedirectResponse
    {
        $this->authorizeManage($request);
        $departure = $this->departure($request, $id);
        $data = $request->validate([
            'type' => ['required', Rule::in(['AIR', 'HOTEL'])], 'supplierName' => ['required', 'string', 'max:160'],
            'reference' => ['nullable', 'string', 'max:160'], 'blockedQuantity' => ['required', 'integer', 'min:1'],
            'releasedQuantity' => ['required', 'integer', 'min:0', 'lte:blockedQuantity'],
            'depositCurrency' => ['required', 'alpha', 'size:3'], 'depositAmount' => ['required', 'numeric', 'min:0'],
            'materializationDate' => ['nullable', 'date_format:Y-m-d'],
            'releaseDeadlineDate' => ['required', 'date_format:Y-m-d'], 'status' => ['required', Rule::in(['ACTIVE', 'RELEASED', 'FINALIZED', 'CANCELLED'])],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        if ($data['releaseDeadlineDate'] > substr($departure->departureDate, 0, 10)) {
            throw ValidationException::withMessages(['releaseDeadlineDate' => 'The release deadline must be on or before departure.']);
        }
        $companyId = $request->attributes->get('atlas.company')->id;
        $values = [...$data, 'supplierName' => trim($data['supplierName']), 'reference' => trim($data['reference'] ?? '') ?: null,
            'depositCurrency' => strtoupper($data['depositCurrency']), 'materializationDate' => $data['materializationDate'] ?? null,
            'notes' => trim($data['notes'] ?? '') ?: null, 'updatedAt' => now()];
        if ($allotmentId) {
            $count = DB::table('TourAllotment')->where('accountBookId', $companyId)->where('departureId', $id)->where('id', $allotmentId)->update($values);
            abort_unless($count, 404);
        } else {
            DB::table('TourAllotment')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId,
                'departureId' => $id, ...$values, 'createdAt' => now()]);
        }

        return back()->with('success', 'Allotment saved.');
    }

    public function deleteAllotment(Request $request, string $id, string $allotmentId): RedirectResponse
    {
        $this->authorizeManage($request);
        $this->departure($request, $id);
        $count = DB::table('TourAllotment')->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('departureId', $id)->where('id', $allotmentId)->delete();
        abort_unless($count, 404);

        return back()->with('success', 'Allotment removed.');
    }

    private function departure(Request $request, string $id): object
    {
        return RecordAccess::table($request, 'TravelDeparture')->where('accountBookId', $request->attributes->get('atlas.company')->id)
            ->where('id', $id)->select('TravelDeparture.*')->selectSub(
                DB::table('User')->select('name')->whereColumn('User.id', 'TravelDeparture.created_by_id'), 'createdBy',
            )->firstOrFail();
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
