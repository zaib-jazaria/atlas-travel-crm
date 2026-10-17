<?php

namespace App\Http\Controllers;

use App\Support\DocumentNumber;
use App\Services\Finance\GeneralLedgerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class FinanceInvoiceController extends Controller
{
    public function create(Request $request, string $kind): InertiaResponse
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $companyId = $request->attributes->get('atlas.company')->id;

        return Inertia::render('Finance/InvoiceForm', [
            'kind' => $kind,
            'parties' => DB::table($definition['partyTable'])->where('accountBookId', $companyId)
                ->where('active', true)->orderBy('name')->get(['id', 'code', 'name', 'currency']),
            'taxCodes' => DB::table('TaxCode')->where('accountBookId', $companyId)->where('active', true)
                ->orderBy('code')->get(['id', 'code', 'name', 'rate']),
            'today' => now('Asia/Kuala_Lumpur')->toDateString(),
        ]);
    }

    public function store(Request $request, string $kind, DocumentNumber $numbers, GeneralLedgerService $ledger): RedirectResponse
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        $validated = $request->validate([
            'partyId' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d'],
            'dueDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:date'],
            'currency' => ['required', 'string', 'size:3'], 'notes' => ['nullable', 'string', 'max:2000'],
            'externalReference' => [$kind === 'invoices' ? 'nullable' : 'prohibited', 'string', 'max:120'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.description' => ['required', 'string', 'max:500'],
            'lines.*.classification' => [$kind === 'invoices' ? 'nullable' : 'prohibited', 'string', 'regex:/^\\d{3}$/'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'lines.*.unitPrice' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'lines.*.discount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'lines.*.taxCodeId' => ['nullable', 'uuid'],
        ]);
        $party = DB::table($definition['partyTable'])->where('accountBookId', $companyId)
            ->where('id', $validated['partyId'])->where('active', true)->first();
        abort_unless($party, 422);

        $documentId = DB::transaction(function () use ($companyId, $kind, $definition, $validated, $numbers, $ledger): string {
            $party = DB::table($definition['partyTable'])->where('accountBookId', $companyId)
                ->where('id', $validated['partyId'])->lockForUpdate()->first();
            abort_unless($party, 422);
            if ($kind === 'invoices' && ! empty($validated['externalReference'])) {
                $existing = DB::table('CustomerInvoice')->where('accountBookId', $companyId)
                    ->where('externalReference', trim($validated['externalReference']))->first();
                if ($existing) {
                    throw ValidationException::withMessages(['externalReference' => 'This external reference is already used by invoice '.$existing->number.'.']);
                }
            }

            $id = (string) Str::uuid();
            $now = now();
            $subtotalCents = 0;
            $taxCents = 0;
            $lines = [];
            foreach ($validated['lines'] as $index => $input) {
                $quantity = (string) $input['quantity'];
                $unitPrice = (string) $input['unitPrice'];
                $discountCents = GeneralLedgerService::toCents((string) ($input['discount'] ?? '0'));
                $baseCents = GeneralLedgerService::quantityPriceToCents($quantity, $unitPrice);
                if ($discountCents > $baseCents) {
                    throw ValidationException::withMessages(["lines.{$index}.discount" => 'Line discount cannot exceed the line value.']);
                }
                $lineSubtotalCents = $baseCents - $discountCents;
                $taxCode = null;
                if (! empty($input['taxCodeId'])) {
                    $taxCode = DB::table('TaxCode')->where('accountBookId', $companyId)
                        ->where('id', $input['taxCodeId'])->where('active', true)->first();
                    if (! $taxCode) {
                        throw ValidationException::withMessages(["lines.{$index}.taxCodeId" => 'Select a tax code from this company.']);
                    }
                }
                $rate = $taxCode?->rate ?? '0';
                $lineTaxCents = GeneralLedgerService::rateOfCents($lineSubtotalCents, (string) $rate);
                $subtotalCents += $lineSubtotalCents;
                $taxCents += $lineTaxCents;
                $lines[] = ['itemId' => null, 'classification' => $input['classification'] ?? null, 'description' => trim($input['description']),
                    'quantity' => $quantity, 'unitPrice' => $unitPrice,
                    'discount' => GeneralLedgerService::fromCents($discountCents), 'taxCodeId' => $taxCode?->id,
                    'taxAmount' => GeneralLedgerService::fromCents($lineTaxCents), 'subtotal' => GeneralLedgerService::fromCents($lineSubtotalCents),
                    'total' => GeneralLedgerService::fromCents($lineSubtotalCents + $lineTaxCents), 'lineNo' => $index + 1];
            }
            $totalCents = $subtotalCents + $taxCents;
            $number = $numbers->next($companyId, $definition['prefix']);
            DB::table($definition['table'])->insert([
                'id' => $id, 'accountBookId' => $companyId, $definition['partyKey'] => $party->id,
                'number' => $number, 'date' => $validated['date'], 'dueDate' => $validated['dueDate'],
                'currency' => strtoupper($validated['currency']), 'subtotal' => GeneralLedgerService::fromCents($subtotalCents),
                'taxTotal' => GeneralLedgerService::fromCents($taxCents), 'total' => GeneralLedgerService::fromCents($totalCents), 'paid' => '0.00',
                'balance' => GeneralLedgerService::fromCents($totalCents), 'status' => 'ISSUED', 'notes' => $validated['notes'] ?? null,
                ...($kind === 'invoices' ? ['exchangeRate' => 1, 'externalReference' => $validated['externalReference'] ?? null,
                    'einvoiceStatus' => 'NOT_SUBMITTED'] : []),
                'createdAt' => $now, 'updatedAt' => $now,
            ]);
            foreach ($lines as $line) {
                DB::table($definition['lineTable'])->insert(['id' => (string) Str::uuid(), 'invoiceId' => $id, ...$line]);
            }
            if ($kind === 'invoices') {
                DB::table('Customer')->where('accountBookId', $companyId)->where('id', $party->id)
                    ->increment('outstanding', GeneralLedgerService::fromCents($totalCents), ['updatedAt' => $now]);
            } else {
                DB::table('Supplier')->where('accountBookId', $companyId)->where('id', $party->id)
                    ->increment('outstanding', GeneralLedgerService::fromCents($totalCents), ['updatedAt' => $now]);
            }
            $this->postJournal($companyId, $kind, $number, $validated['date'], $subtotalCents, $taxCents, $totalCents, $ledger);

            return $id;
        }, 3);

        return redirect()->route('finance.documents.show', ['kind' => $kind, 'id' => $documentId])->with('success', 'Finance document created and posted.');
    }

    private function postJournal(string $companyId, string $kind, string $number, string $date,
        int $subtotalCents, int $taxCents, int $totalCents, GeneralLedgerService $ledger): void
    {
        $fiscalYear = DB::table('FiscalYear')->where('accountBookId', $companyId)->where('startDate', '<=', $date)
            ->where('endDate', '>=', $date)->where('closed', false)->first();
        $accountCodes = $kind === 'invoices' ? ['1200', '4000', '2100'] : ['5000', '2000', '2110'];
        $accounts = DB::table('Account')->where('accountBookId', $companyId)->whereIn('code', $accountCodes)->get()->keyBy('code');
        $required = $kind === 'invoices' ? ['1200', '4000'] : ['5000', '2000'];
        if (! $fiscalYear || collect($required)->contains(fn ($code) => ! $accounts->has($code))) {
            throw ValidationException::withMessages(['date' => 'An open fiscal year and the required control accounts are needed to issue and post this document.']);
        }
        $lines = $kind === 'invoices'
            ? [['code' => '1200', 'debitCents' => $totalCents, 'creditCents' => 0], ['code' => '4000', 'debitCents' => 0, 'creditCents' => $subtotalCents]]
            : [['code' => '5000', 'debitCents' => $subtotalCents, 'creditCents' => 0], ['code' => '2000', 'debitCents' => 0, 'creditCents' => $totalCents]];
        if ($taxCents > 0) {
            $taxCode = $kind === 'invoices' ? '2100' : ($accounts->has('2110') ? '2110' : '2100');
            if (! $accounts->has($taxCode)) {
                throw ValidationException::withMessages(['date' => 'The tax control account is missing for this document.']);
            }
            $lines[] = $kind === 'invoices' ? ['code' => $taxCode, 'debitCents' => 0, 'creditCents' => $taxCents]
                : ['code' => $taxCode, 'debitCents' => $taxCents, 'creditCents' => 0];
        }
        $ledger->post($companyId, $date, 'Auto-posted from '.($kind === 'invoices' ? 'invoice ' : 'supplier bill ').$number, $number,
            array_map(fn (array $line): array => ['accountId' => $accounts[$line['code']]->id,
                'debitCents' => $line['debitCents'], 'creditCents' => $line['creditCents'], 'description' => $number], $lines));
    }

    private function definition(string $kind): array
    {
        return match ($kind) {
            'invoices' => ['partyTable' => 'Customer', 'table' => 'CustomerInvoice', 'partyKey' => 'customerId', 'lineTable' => 'CustomerInvoiceLine', 'prefix' => 'INV'],
            'supplier-bills' => ['partyTable' => 'Supplier', 'table' => 'SupplierInvoice', 'partyKey' => 'supplierId', 'lineTable' => 'SupplierInvoiceLine', 'prefix' => 'SINV'],
            default => abort(404),
        };
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
