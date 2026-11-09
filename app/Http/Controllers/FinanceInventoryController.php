<?php

namespace App\Http\Controllers;

use App\Services\Finance\GeneralLedgerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class FinanceInventoryController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $items = DB::table('Item')->where('accountBookId', $companyId)->orderBy('code')->get();
        $movements = DB::table('StockMovement as m')->join('Item as i', function ($join): void {
            $join->on('i.id', '=', 'm.itemId')->on('i.accountBookId', '=', 'm.accountBookId');
        })
            ->where('m.accountBookId', $companyId)->where('i.accountBookId', $companyId)
            ->orderByDesc('m.createdAt')->limit(100)
            ->get(['m.id', 'm.itemId', 'm.type', 'm.quantity', 'm.unitCost', 'm.reference', 'm.notes', 'm.createdAt', 'i.code as itemCode', 'i.name as itemName']);

        return Inertia::render('Finance/Inventory', ['items' => $items, 'movements' => $movements]);
    }

    public function storeItem(Request $request): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'code' => ['required', 'string', 'max:80', Rule::unique('Item', 'code')->where('accountBookId', $companyId)],
            'name' => ['required', 'string', 'max:180'], 'barcode' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'], 'uom' => ['required', 'string', 'max:20'],
            'cost' => ['required', 'numeric', 'min:0', 'decimal:0,4'], 'price' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'reorderLevel' => ['required', 'numeric', 'min:0', 'decimal:0,4'], 'classification' => ['nullable', 'string', 'max:20'],
        ]);
        DB::table('Item')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId, ...$data, 'onHand' => 0, 'active' => true, 'createdAt' => now(), 'updatedAt' => now()]);

        return back()->with('success', 'Inventory item created. Add opening stock with a recorded movement.');
    }

    public function updateItem(Request $request, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        abort_unless(DB::table('Item')->where('accountBookId', $companyId)->where('id', $id)->exists(), 404);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:80', Rule::unique('Item', 'code')->where('accountBookId', $companyId)->ignore($id)],
            'name' => ['required', 'string', 'max:180'], 'barcode' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'], 'uom' => ['required', 'string', 'max:20'],
            'cost' => ['required', 'numeric', 'min:0', 'decimal:0,4'], 'price' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'reorderLevel' => ['required', 'numeric', 'min:0', 'decimal:0,4'], 'classification' => ['nullable', 'string', 'max:20'],
            'active' => ['required', 'boolean'],
        ]);
        DB::table('Item')->where('accountBookId', $companyId)->where('id', $id)->update([...$data, 'updatedAt' => now()]);

        return back()->with('success', 'Inventory item updated.');
    }

    public function storeMovement(Request $request): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'itemId' => ['required', 'string', 'max:80'], 'type' => ['required', Rule::in(['RECEIVE', 'ISSUE', 'ADJUST', 'TRANSFER'])],
            'quantity' => ['required', 'numeric', 'not_in:0', 'decimal:0,4'], 'unitCost' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'reference' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $quantityUnits = GeneralLedgerService::toQuantityUnits(ltrim((string) $data['quantity'], '-')) * (str_starts_with((string) $data['quantity'], '-') ? -1 : 1);
        abort_if(($data['type'] === 'RECEIVE' && $quantityUnits < 0) || ($data['type'] === 'ISSUE' && $quantityUnits > 0), 422, 'Receive quantity must be positive and issue quantity must be negative.');
        DB::transaction(function () use ($data, $companyId): void {
            $item = DB::table('Item')->where('accountBookId', $companyId)->where('id', $data['itemId'])->where('active', true)->lockForUpdate()->first();
            abort_unless($item, 404, 'Select an active item from this company.');
            $quantityUnits = GeneralLedgerService::toQuantityUnits(ltrim((string) $data['quantity'], '-')) * (str_starts_with((string) $data['quantity'], '-') ? -1 : 1);
            $currentUnits = GeneralLedgerService::toQuantityUnits((string) $item->onHand);
            $newUnits = $currentUnits + $quantityUnits;
            abort_if($newUnits < 0, 422, 'This movement would make on-hand stock negative.');
            $now = now();
            DB::table('StockMovement')->insert([
                'id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'itemId' => $item->id,
                'type' => $data['type'], 'quantity' => GeneralLedgerService::fromQuantityUnits($quantityUnits), 'unitCost' => $data['unitCost'],
                'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'createdAt' => $now,
            ]);
            DB::table('Item')->where('id', $item->id)->update(['onHand' => GeneralLedgerService::fromQuantityUnits($newUnits), 'updatedAt' => $now]);
        }, 3);

        return back()->with('success', 'Stock movement saved and on-hand quantity updated.');
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
