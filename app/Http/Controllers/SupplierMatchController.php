<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SupplierMatchController extends Controller
{
    public function store(Request $request, string $departureId): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'supplierInvoiceId' => ['required', 'uuid'], 'componentId' => ['nullable', 'uuid'],
            'amountOriginal' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'fxRate' => ['required', 'numeric', 'gt:0', 'decimal:0,8'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($request, $companyId, $departureId, $data): void {
            $departure = DB::table('TravelDeparture')->where('accountBookId', $companyId)->where('id', $departureId)->first();
            abort_unless($departure, 404);
            $bill = DB::table('SupplierInvoice')->where('accountBookId', $companyId)->where('id', $data['supplierInvoiceId'])
                ->where('status', '!=', 'VOID')->lockForUpdate()->first();
            abort_unless($bill, 404);
            if ($bill->currency === 'MYR' && (float) $data['fxRate'] !== 1.0) {
                throw ValidationException::withMessages(['fxRate' => 'MYR supplier bills use an FX rate of 1.']);
            }
            if ($data['componentId'] ?? null) {
                $component = DB::table('TourCostComponent as component')->join('TourCostSheet as sheet', 'sheet.id', '=', 'component.costSheetId')
                    ->where('sheet.accountBookId', $companyId)->where('sheet.departureId', $departureId)
                    ->where('component.id', $data['componentId'])->first();
                if (! $component) {
                    throw ValidationException::withMessages(['componentId' => 'Cost component must belong to this departure.']);
                }
            }
            $allocatedCents = DB::table('TourSupplierBillMatch')->where('accountBookId', $companyId)
                ->where('supplierInvoiceId', $bill->id)->pluck('amountOriginal')
                ->sum(fn ($amount) => (int) round((float) $amount * 100));
            $amountCents = (int) round((float) $data['amountOriginal'] * 100);
            if ($allocatedCents + $amountCents > (int) round((float) $bill->total * 100)) {
                throw ValidationException::withMessages(['amountOriginal' => 'This amount exceeds the unallocated supplier bill total.']);
            }
            DB::table('TourSupplierBillMatch')->insert([
                'id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'departureId' => $departureId,
                'componentId' => $data['componentId'] ?? null, 'supplierInvoiceId' => $bill->id,
                'amountOriginal' => $data['amountOriginal'], 'fxRate' => $data['fxRate'],
                'amountMyr' => round((float) $data['amountOriginal'] * (float) $data['fxRate'], 2),
                'notes' => trim($data['notes'] ?? '') ?: null, 'createdById' => $request->user()->id, 'createdAt' => now(),
            ]);
        });

        return back()->with('success', 'Supplier bill matched to departure.');
    }

    public function destroy(Request $request, string $departureId, string $matchId): RedirectResponse
    {
        $this->authorizeManage($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        abort_unless(DB::table('TravelDeparture')->where('accountBookId', $companyId)->where('id', $departureId)->exists(), 404);
        $deleted = DB::table('TourSupplierBillMatch')->where('accountBookId', $companyId)
            ->where('departureId', $departureId)->where('id', $matchId)->delete();
        abort_unless($deleted, 404);

        return back()->with('success', 'Supplier bill match removed.');
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
