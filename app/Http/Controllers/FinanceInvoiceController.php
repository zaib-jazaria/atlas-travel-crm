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
            'branches' => DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'numberSettings' => DB::table('AtlasFinanceDocumentNumber')->where('accountBookId', $companyId)->where('documentType', $kind === 'invoices' ? 'INV' : 'SINV')->get(['branchId', 'editableOnEntry']),
            'departures' => $kind === 'supplier-bills' ? DB::table('TravelDeparture as departure')->join('TravelPackage as package', function ($join): void {
                $join->on('package.id', '=', 'departure.packageId')->on('package.accountBookId', '=', 'departure.accountBookId');
            })->where('departure.accountBookId', $companyId)->where('package.accountBookId', $companyId)->whereNotIn('departure.status', ['CANCELLED', 'COMPLETED'])->orderBy('departure.departureDate')->get(['departure.id', 'departure.departureDate', 'package.name as packageName']) : [],
            'today' => now('Asia/Kuala_Lumpur')->toDateString(),
        ]);
    }

    public function edit(Request $request, string $id): InertiaResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $invoice = DB::table('CustomerInvoice')->where('accountBookId', $companyId)->where('id', $id)->first();
        abort_unless($invoice, 404);
        $this->assertEditable($companyId, $invoice);

        return Inertia::render('Finance/InvoiceForm', [
            'kind' => 'invoices',
            'parties' => DB::table('Customer')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name', 'currency']),
            'taxCodes' => DB::table('TaxCode')->where('accountBookId', $companyId)->where('active', true)->orderBy('code')->get(['id', 'code', 'name', 'rate']),
            'branches' => DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'today' => now('Asia/Kuala_Lumpur')->toDateString(),
            'invoice' => [
                'id' => $invoice->id, 'partyId' => $invoice->customerId, 'date' => $invoice->date,
                'dueDate' => $invoice->dueDate, 'currency' => $invoice->currency, 'notes' => $invoice->notes ?? '',
                'lines' => DB::table('CustomerInvoiceLine')->where('invoiceId', $id)->where('quantity', '!=', 0)->orderBy('lineNo')
                    ->get(['description', 'classification', 'quantity', 'unitPrice', 'discount', 'taxCodeId'])->map(fn (object $line): array => (array) $line)->all(),
            ],
        ]);
    }

    public function update(Request $request, string $id, GeneralLedgerService $ledger, DocumentNumber $numbers): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'partyId' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d'],
            'dueDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:date'],
            'branchId' => ['nullable', 'uuid', Rule::exists('AtlasBranch', 'id')->where('accountBookId', $companyId)->where('active', true)],
            'documentNumber' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,79}$/'],
            'currency' => ['required', 'string', 'size:3'], 'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'], 'lines.*.description' => ['required', 'string', 'max:500'],
            'lines.*.classification' => ['nullable', 'string', 'regex:/^\d{3}$/'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'], 'lines.*.unitPrice' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'lines.*.discount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'lines.*.taxCodeId' => ['nullable', 'uuid'],
        ]);

        DB::transaction(function () use ($companyId, $id, $data, $ledger, $numbers): void {
            $invoice = DB::table('CustomerInvoice')->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($invoice, 404);
            $this->assertEditable($companyId, $invoice);
            abort_unless($data['partyId'] === $invoice->customerId && $data['date'] === $invoice->date && strtoupper($data['currency']) === $invoice->currency, 422, 'Customer, invoice date and currency cannot be changed after posting.');

            $subtotalCents = 0;
            $taxCents = 0;
            $lines = [];
            foreach ($data['lines'] as $index => $input) {
                $baseCents = GeneralLedgerService::quantityPriceToCents((string) $input['quantity'], (string) $input['unitPrice']);
                $discountCents = GeneralLedgerService::toCents((string) ($input['discount'] ?? '0'));
                if ($discountCents > $baseCents) {
                    throw ValidationException::withMessages(["lines.{$index}.discount" => 'Line discount cannot exceed the line value.']);
                }
                $lineSubtotal = $baseCents - $discountCents;
                $taxCode = null;
                if (! empty($input['taxCodeId'])) {
                    $taxCode = DB::table('TaxCode')->where('accountBookId', $companyId)->where('id', $input['taxCodeId'])->where('active', true)->first();
                    if (! $taxCode) {
                        throw ValidationException::withMessages(["lines.{$index}.taxCodeId" => 'Select a tax code from this company.']);
                    }
                }
                $lineTax = GeneralLedgerService::rateOfCents($lineSubtotal, (string) ($taxCode?->rate ?? '0'));
                $subtotalCents += $lineSubtotal;
                $taxCents += $lineTax;
                $lines[] = ['itemId' => null, 'classification' => $input['classification'] ?? null, 'description' => trim($input['description']),
                    'quantity' => (string) $input['quantity'], 'unitPrice' => (string) $input['unitPrice'], 'discount' => GeneralLedgerService::fromCents($discountCents),
                    'taxCodeId' => $taxCode?->id, 'taxAmount' => GeneralLedgerService::fromCents($lineTax), 'subtotal' => GeneralLedgerService::fromCents($lineSubtotal),
                    'total' => GeneralLedgerService::fromCents($lineSubtotal + $lineTax), 'lineNo' => $index + 1];
            }
            $totalCents = $subtotalCents + $taxCents;
            $oldCents = GeneralLedgerService::toCents((string) $invoice->total);
            $this->reverseInvoiceJournal($companyId, $invoice->number, $invoice->date, 'Invoice amendment', $numbers);
            $this->postJournal($companyId, 'invoices', $invoice->number, $invoice->date, $subtotalCents, $taxCents, $totalCents, $ledger);
            DB::table('CustomerInvoiceLine')->where('invoiceId', $id)->delete();
            foreach ($lines as $line) {
                DB::table('CustomerInvoiceLine')->insert(['id' => (string) Str::uuid(), 'invoiceId' => $id, ...$line]);
            }
            DB::table('CustomerInvoice')->where('id', $id)->update([
                'dueDate' => $data['dueDate'], 'subtotal' => GeneralLedgerService::fromCents($subtotalCents),
                'taxTotal' => GeneralLedgerService::fromCents($taxCents), 'total' => GeneralLedgerService::fromCents($totalCents),
                'balance' => GeneralLedgerService::fromCents($totalCents), 'notes' => $data['notes'] ?? null, 'updatedAt' => now(),
            ]);
            $difference = $totalCents - $oldCents;
            if ($difference > 0) {
                DB::table('Customer')->where('accountBookId', $companyId)->where('id', $invoice->customerId)->increment('outstanding', GeneralLedgerService::fromCents($difference), ['updatedAt' => now()]);
            } elseif ($difference < 0) {
                DB::table('Customer')->where('accountBookId', $companyId)->where('id', $invoice->customerId)->decrement('outstanding', GeneralLedgerService::fromCents(abs($difference)), ['updatedAt' => now()]);
            }
        }, 3);

        return redirect()->route('finance.documents.show', ['kind' => 'invoices', 'id' => $id])->with('success', 'Invoice updated and its ledger posting replaced with an auditable reversal and reposting.');
    }

    public function void(Request $request, string $id, DocumentNumber $numbers): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        DB::transaction(function () use ($companyId, $id, $request, $numbers): void {
            $invoice = DB::table('CustomerInvoice')->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($invoice, 404);
            $this->assertEditable($companyId, $invoice);
            $this->reverseInvoiceJournal($companyId, $invoice->number, now('Asia/Kuala_Lumpur')->toDateString(), trim((string) $request->input('reason')), $numbers);
            DB::table('Customer')->where('accountBookId', $companyId)->where('id', $invoice->customerId)->decrement('outstanding', $invoice->balance, ['updatedAt' => now()]);
            DB::table('CustomerInvoice')->where('id', $id)->update(['status' => 'VOID', 'balance' => '0.00', 'updatedAt' => now()]);
        }, 3);

        return back()->with('success', 'Invoice voided with a separate posted reversal entry.');
    }

    private function assertEditable(string $companyId, object $invoice): void
    {
        abort_unless($invoice->status === 'ISSUED' && ($invoice->einvoiceStatus ?? 'NOT_SUBMITTED') === 'NOT_SUBMITTED', 409, 'Only issued invoices that have not entered MyInvois can be edited or voided.');
        abort_if(GeneralLedgerService::toCents((string) $invoice->paid) > 0, 409, 'An invoice with a recorded payment cannot be edited or voided.');
        abort_if(GeneralLedgerService::toCents((string) $invoice->balance) !== GeneralLedgerService::toCents((string) $invoice->total), 409, 'Invoice balance does not match its total; reconcile it before editing or voiding.');
        abort_if(DB::table('CustomerPaymentApplication')->where('invoiceId', $invoice->id)->exists(), 409, 'An invoice with applied payments cannot be edited or voided.');
        abort_if(DB::table('EinvoiceSubmission')->where('accountBookId', $companyId)->where('invoiceId', $invoice->id)->exists(), 409, 'An invoice with a MyInvois submission record cannot be edited or voided.');
    }

    private function reverseInvoiceJournal(string $companyId, string $invoiceNumber, string $date, string $reason, DocumentNumber $numbers): void
    {
        $original = DB::table('JournalEntry')->where('accountBookId', $companyId)->where('reference', $invoiceNumber)->where('status', 'POSTED')->lockForUpdate()->first();
        abort_unless($original, 409, 'The original invoice ledger entry could not be found; no change was made.');
        $year = DB::table('FiscalYear')->where('accountBookId', $companyId)->where('startDate', '<=', $date)->where('endDate', '>=', $date)->where('closed', false)->first();
        abort_unless($year, 422, 'The reversal date must be in an open fiscal year.');
        $originalLines = DB::table('JournalLine')->where('journalId', $original->id)->get();
        abort_if($originalLines->count() < 2, 409, 'The original invoice ledger entry has no valid posting lines.');
        $reversalId = (string) Str::uuid();
        $now = now();
        $number = $numbers->next($companyId, 'JV', 4);
        DB::table('JournalEntry')->insert(['id' => $reversalId, 'accountBookId' => $companyId, 'number' => $number, 'fiscalYearId' => $year->id,
            'date' => $date, 'description' => 'Reversal of '.$invoiceNumber.': '.$reason, 'reference' => $invoiceNumber, 'status' => 'POSTED',
            'totalDebit' => $original->totalDebit, 'totalCredit' => $original->totalCredit, 'createdAt' => $now, 'updatedAt' => $now]);
        foreach ($originalLines as $line) {
            DB::table('JournalLine')->insert(['id' => (string) Str::uuid(), 'journalId' => $reversalId, 'accountId' => $line->accountId,
                'description' => 'Reversal: '.($line->description ?? $invoiceNumber), 'debit' => $line->credit, 'credit' => $line->debit]);
        }
        DB::table('JournalEntry')->where('id', $original->id)->update(['status' => 'REVERSED', 'updatedAt' => $now]);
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
            'departureId' => [$kind === 'supplier-bills' ? 'nullable' : 'prohibited', 'uuid', Rule::exists('TravelDeparture', 'id')->where('accountBookId', $companyId)],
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
            $number = $numbers->next($companyId, $definition['prefix'], 5, $validated['branchId'] ?? null, $validated['documentNumber'] ?? null);
            DB::table($definition['table'])->insert([
                'id' => $id, 'accountBookId' => $companyId, $definition['partyKey'] => $party->id,
                'number' => $number, 'date' => $validated['date'], 'dueDate' => $validated['dueDate'],
                'currency' => strtoupper($validated['currency']), 'subtotal' => GeneralLedgerService::fromCents($subtotalCents),
                'taxTotal' => GeneralLedgerService::fromCents($taxCents), 'total' => GeneralLedgerService::fromCents($totalCents), 'paid' => '0.00',
                'balance' => GeneralLedgerService::fromCents($totalCents), 'status' => 'ISSUED', 'notes' => $validated['notes'] ?? null,
                ...($kind === 'supplier-bills' ? ['departureId' => $validated['departureId'] ?? null] : []),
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
            $this->postJournal($companyId, $kind, $number, $validated['date'], $subtotalCents, $taxCents, $totalCents, $ledger, $validated['branchId'] ?? null);

            return $id;
        }, 3);

        return redirect()->route('finance.documents.show', ['kind' => $kind, 'id' => $documentId])->with('success', 'Finance document created and posted.');
    }

    private function postJournal(string $companyId, string $kind, string $number, string $date,
        int $subtotalCents, int $taxCents, int $totalCents, GeneralLedgerService $ledger, ?string $branchId = null): void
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
                'debitCents' => $line['debitCents'], 'creditCents' => $line['creditCents'], 'description' => $number], $lines), $branchId);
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
