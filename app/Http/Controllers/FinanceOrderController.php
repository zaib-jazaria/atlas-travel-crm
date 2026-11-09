<?php

namespace App\Http\Controllers;

use App\Services\Finance\GeneralLedgerService;
use App\Support\DocumentNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class FinanceOrderController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $sales = DB::table('SalesOrder as o')->join('Customer as p', function ($join): void {
            $join->on('p.id', '=', 'o.customerId')->on('p.accountBookId', '=', 'o.accountBookId');
        })->where('o.accountBookId', $companyId)->where('p.accountBookId', $companyId)->orderByDesc('o.date')->limit(100)->get(['o.*', 'p.name as partyName']);
        $purchases = DB::table('PurchaseOrder as o')->join('Supplier as p', function ($join): void {
            $join->on('p.id', '=', 'o.supplierId')->on('p.accountBookId', '=', 'o.accountBookId');
        })->where('o.accountBookId', $companyId)->where('p.accountBookId', $companyId)->orderByDesc('o.date')->limit(100)->get(['o.*', 'p.name as partyName']);
        $customers = DB::table('Customer')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name', 'currency']);
        $suppliers = DB::table('Supplier')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name', 'currency']);
        $items = DB::table('Item')->where('accountBookId', $companyId)->where('active', true)->orderBy('code')->get(['id', 'code', 'name', 'uom', 'price', 'cost']);
        $taxCodes = DB::table('TaxCode')->where('accountBookId', $companyId)->where('active', true)->orderBy('code')->get(['id', 'code', 'name', 'rate']);
        $salesIds = $sales->pluck('id');
        $purchaseIds = $purchases->pluck('id');
        $salesLines = DB::table('SalesOrderLine as l')->whereIn('l.orderId', $salesIds)->orderBy('l.lineNo')->get()->groupBy('orderId');
        $purchaseLines = DB::table('PurchaseOrderLine as l')->whereIn('l.orderId', $purchaseIds)->orderBy('l.lineNo')->get()->groupBy('orderId');
        foreach ($sales as $order) {
            $order->lines = $salesLines->get($order->id, collect())->values();
        }
        foreach ($purchases as $order) {
            $order->lines = $purchaseLines->get($order->id, collect())->values();
            foreach ($order->lines as $line) {
                $line->receivedQuantity = $line->itemId ? GeneralLedgerService::toQuantityUnits((string) DB::table('StockMovement')->where('accountBookId', $companyId)->where('itemId', $line->itemId)
                    ->where('type', 'RECEIVE')->where('reference', 'PO-RECEIPT:'.$order->number)->where('notes', 'like', 'line:'.$line->id.'%')->sum('quantity')) / 10000 : 0;
            }
        }

        $branches = DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name']);
        $numberSettings = DB::table('AtlasFinanceDocumentNumber')->where('accountBookId', $companyId)->whereIn('documentType', ['SO', 'PO'])->get(['documentType', 'branchId', 'editableOnEntry']);

        return Inertia::render('Finance/Orders', ['salesOrders' => $sales, 'purchaseOrders' => $purchases, 'customers' => $customers, 'suppliers' => $suppliers, 'items' => $items, 'taxCodes' => $taxCodes, 'branches' => $branches, 'numberSettings' => $numberSettings]);
    }

    public function deliveryOrders(Request $request): Response
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $orders = DB::table('SalesOrder as o')
            ->join('Customer as c', function ($join): void {
                $join->on('c.id', '=', 'o.customerId')->on('c.accountBookId', '=', 'o.accountBookId');
            })
            ->where('o.accountBookId', $companyId)
            ->where('c.accountBookId', $companyId)
            ->orderByDesc('o.date')
            ->limit(100)
            ->get(['o.id', 'o.number', 'o.date', 'o.status', 'o.total', 'c.code as customerCode', 'c.name as customerName']);

        $lines = DB::table('SalesOrderLine')
            ->whereIn('orderId', $orders->pluck('id'))
            ->orderBy('lineNo')
            ->get(['orderId', 'description', 'quantity'])
            ->groupBy('orderId');

        foreach ($orders as $order) {
            $order->lines = $lines->get($order->id, collect())->values();
        }

        return Inertia::render('Finance/DeliveryOrders', ['orders' => $orders]);
    }

    public function store(Request $request, string $kind, DocumentNumber $numbers): RedirectResponse
    {
        $this->authorizeFinance($request);
        $isSales = $this->isSales($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        $partyKey = $isSales ? 'customerId' : 'supplierId';
        $partyTable = $isSales ? 'Customer' : 'Supplier';
        $data = $request->validate([
            $partyKey => ['required', 'string', 'max:80'], 'date' => ['required', 'date_format:Y-m-d'], 'branchId' => ['nullable', 'uuid', Rule::exists('AtlasBranch', 'id')->where('accountBookId', $companyId)->where('active', true)], 'documentNumber' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,79}$/'], 'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'], 'lines.*.itemId' => ['nullable', 'string', 'max:80'],
            'lines.*.description' => ['required', 'string', 'max:300'], 'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'lines.*.unitPrice' => ['required', 'numeric', 'min:0', 'decimal:0,4'], 'lines.*.discount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'lines.*.taxCodeId' => ['nullable', 'string', 'max:80'],
        ]);
        abort_unless(DB::table($partyTable)->where('accountBookId', $companyId)->where('id', $data[$partyKey])->where('active', true)->exists(), 422, 'Select an active customer or supplier in this company.');
        $rows = $this->prepareLines($companyId, $data['lines']);
        DB::transaction(function () use ($isSales, $companyId, $partyKey, $data, $rows, $numbers): void {
            $now = now();
            $id = (string) Str::uuid();
            $headerTable = $isSales ? 'SalesOrder' : 'PurchaseOrder';
            $lineTable = $isSales ? 'SalesOrderLine' : 'PurchaseOrderLine';
            $number = $numbers->next($companyId, $isSales ? 'SO' : 'PO', 5, $data['branchId'] ?? null, $data['documentNumber'] ?? null);
            $subtotal = array_sum(array_column($rows, 'subtotalCents'));
            $tax = array_sum(array_column($rows, 'taxCents'));
            DB::table($headerTable)->insert([
                'id' => $id, 'accountBookId' => $companyId, $partyKey => $data[$partyKey], 'number' => $number,
                'date' => $data['date'], 'subtotal' => $this->decimalFromCents($subtotal), 'taxTotal' => $this->decimalFromCents($tax),
                'total' => $this->decimalFromCents($subtotal + $tax), 'status' => 'OPEN', 'notes' => $data['notes'] ?? null,
                'createdAt' => $now, 'updatedAt' => $now,
            ]);
            foreach ($rows as $index => $line) {
                unset($line['subtotalCents'], $line['taxCents']);
                DB::table($lineTable)->insert(['id' => (string) Str::uuid(), 'orderId' => $id, 'lineNo' => $index + 1, ...$line]);
            }
        }, 3);

        return back()->with('success', ($isSales ? 'Sales order' : 'Purchase order').' created.');
    }

    public function update(Request $request, string $kind, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $isSales = $this->isSales($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        $table = $isSales ? 'SalesOrder' : 'PurchaseOrder';
        $order = DB::table($table)->where('accountBookId', $companyId)->where('id', $id)->first();
        abort_unless($order, 404);
        abort_unless($order->status === 'OPEN', 409, 'Only open orders can be changed.');
        $data = $request->validate(['status' => ['required', Rule::in(['OPEN', 'CLOSED', 'CANCELLED'])], 'date' => ['required', 'date_format:Y-m-d'], 'notes' => ['nullable', 'string', 'max:1000']]);
        DB::table($table)->where('id', $id)->update([...$data, 'updatedAt' => now()]);

        return back()->with('success', 'Order updated.');
    }

    public function destroy(Request $request, string $kind, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $isSales = $this->isSales($kind);
        $table = $isSales ? 'SalesOrder' : 'PurchaseOrder';
        $lineTable = $isSales ? 'SalesOrderLine' : 'PurchaseOrderLine';
        $order = DB::table($table)->where('accountBookId', $companyId)->where('id', $id)->first();
        abort_unless($order, 404);
        abort_unless($order->status === 'OPEN', 409, 'Only open orders can be deleted.');
        DB::transaction(function () use ($id, $table, $lineTable): void {
            DB::table($lineTable)->where('orderId', $id)->delete();
            DB::table($table)->where('id', $id)->delete();
        });

        return back()->with('success', 'Open order deleted.');
    }

    public function receivePurchaseOrder(Request $request, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.lineId' => ['required', 'string', 'max:80'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'reference' => ['nullable', 'string', 'max:120'],
            'receivedAt' => ['required', 'date_format:Y-m-d'],
        ]);

        DB::transaction(function () use ($id, $companyId, $data): void {
            $order = DB::table('PurchaseOrder')->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            abort_unless($order->status === 'OPEN', 409, 'Only open purchase orders can receive stock.');
            $orderLines = DB::table('PurchaseOrderLine')->where('orderId', $id)->get()->keyBy('id');
            $seen = [];
            foreach ($data['lines'] as $index => $receipt) {
                $lineId = $receipt['lineId'];
                abort_if(isset($seen[$lineId]), 422, 'A purchase order line may appear only once in a receipt.');
                $seen[$lineId] = true;
                $line = $orderLines->get($lineId);
                abort_unless($line && $line->itemId, 422, "Receipt row {$index} is not a tracked inventory item.");
                $item = DB::table('Item')->where('accountBookId', $companyId)->where('id', $line->itemId)->lockForUpdate()->first();
                abort_unless($item, 422, "Receipt row {$index} refers to an item outside this company.");
                $marker = 'PO-RECEIPT:'.$order->number;
                $receivedUnits = GeneralLedgerService::toQuantityUnits((string) DB::table('StockMovement')->where('accountBookId', $companyId)->where('itemId', $item->id)
                    ->where('type', 'RECEIVE')->where('reference', $marker)->where('notes', 'like', 'line:'.$lineId.'%')->sum('quantity'));
                $orderedUnits = GeneralLedgerService::toQuantityUnits((string) $line->quantity);
                $quantityUnits = GeneralLedgerService::toQuantityUnits((string) $receipt['quantity']);
                abort_if($quantityUnits > $orderedUnits - $receivedUnits, 422, "Received quantity cannot exceed the remaining quantity for {$line->description}.");
                $now = now();
                DB::table('StockMovement')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId, 'itemId' => $item->id,
                    'type' => 'RECEIVE', 'quantity' => $this->decimalFromQuantityUnits($quantityUnits), 'unitCost' => $line->unitPrice,
                    'reference' => $marker, 'notes' => 'line:'.$lineId.($data['reference'] ? ' · '.$data['reference'] : ''), 'createdAt' => $data['receivedAt'].' '.now()->format('H:i:s')]);
                $newOnHand = GeneralLedgerService::toQuantityUnits((string) $item->onHand) + $quantityUnits;
                DB::table('Item')->where('id', $item->id)->update(['onHand' => $this->decimalFromQuantityUnits($newOnHand), 'updatedAt' => $now]);
            }

            $allReceived = true;
            foreach ($orderLines->whereNotNull('itemId') as $line) {
                $receivedUnits = GeneralLedgerService::toQuantityUnits((string) DB::table('StockMovement')->where('accountBookId', $companyId)->where('itemId', $line->itemId)
                    ->where('type', 'RECEIVE')->where('reference', 'PO-RECEIPT:'.$order->number)->where('notes', 'like', 'line:'.$line->id.'%')->sum('quantity'));
                if ($receivedUnits < GeneralLedgerService::toQuantityUnits((string) $line->quantity)) {
                    $allReceived = false;
                    break;
                }
            }
            if ($allReceived) {
                DB::table('PurchaseOrder')->where('id', $id)->update(['status' => 'CLOSED', 'updatedAt' => now()]);
            }
        }, 3);

        return back()->with('success', 'Purchase receipt saved. Inventory quantities were updated from the received lines.');
    }

    private function prepareLines(string $companyId, array $lines): array
    {
        $prepared = [];
        foreach ($lines as $index => $line) {
            if (! empty($line['itemId']) && ! DB::table('Item')->where('accountBookId', $companyId)->where('id', $line['itemId'])->where('active', true)->exists()) {
                throw ValidationException::withMessages(["lines.{$index}.itemId" => 'Choose an active item from this company.']);
            }
            $rate = '0';
            if (! empty($line['taxCodeId'])) {
                $tax = DB::table('TaxCode')->where('accountBookId', $companyId)->where('id', $line['taxCodeId'])->where('active', true)->first();
                if (! $tax) {
                    throw ValidationException::withMessages(["lines.{$index}.taxCodeId" => 'Choose an active tax code from this company.']);
                }
                $rate = (string) $tax->rate;
            }
            $quantity = (string) $line['quantity'];
            $unitPrice = (string) $line['unitPrice'];
            $discountCents = GeneralLedgerService::toCents((string) ($line['discount'] ?? '0'));
            $subtotalCents = max(0, GeneralLedgerService::quantityPriceToCents($quantity, $unitPrice) - $discountCents);
            $taxCents = GeneralLedgerService::rateOfCents($subtotalCents, $rate);
            $prepared[] = [
                'itemId' => $line['itemId'] ?? null, 'description' => trim($line['description']),
                'quantity' => $quantity, 'unitPrice' => $unitPrice, 'discount' => $this->decimalFromCents($discountCents),
                'taxCodeId' => $line['taxCodeId'] ?? null, 'taxAmount' => $this->decimalFromCents($taxCents),
                'subtotal' => $this->decimalFromCents($subtotalCents), 'total' => $this->decimalFromCents($subtotalCents + $taxCents),
                'subtotalCents' => $subtotalCents, 'taxCents' => $taxCents,
            ];
        }

        return $prepared;
    }

    private function decimalFromCents(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function decimalFromQuantityUnits(int $units): string
    {
        return intdiv($units, 10000).'.'.str_pad((string) ($units % 10000), 4, '0', STR_PAD_LEFT);
    }

    private function isSales(string $kind): bool
    {
        abort_unless(in_array($kind, ['sales', 'purchases'], true), 404);

        return $kind === 'sales';
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
