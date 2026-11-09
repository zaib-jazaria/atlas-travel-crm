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

class FinanceAdjustmentController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $creditNotes = DB::table('CreditNote as n')->join('Customer as p', function ($join): void {
            $join->on('p.id', '=', 'n.customerId')->on('p.accountBookId', '=', 'n.accountBookId');
        })
            ->where('n.accountBookId', $companyId)->where('p.accountBookId', $companyId)
            ->orderByDesc('n.date')->limit(100)->get(['n.*', 'p.name as partyName']);
        $debitNotes = DB::table('DebitNote as n')->join('Supplier as p', function ($join): void {
            $join->on('p.id', '=', 'n.supplierId')->on('p.accountBookId', '=', 'n.accountBookId');
        })
            ->where('n.accountBookId', $companyId)->where('p.accountBookId', $companyId)
            ->orderByDesc('n.date')->limit(100)->get(['n.*', 'p.name as partyName']);
        $creditNotes->each(fn ($note) => $note->partyId = $note->customerId);
        $debitNotes->each(fn ($note) => $note->partyId = $note->supplierId);

        return Inertia::render('Finance/Adjustments', [
            'creditNotes' => $creditNotes,
            'debitNotes' => $debitNotes,
            'customers' => DB::table('Customer')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'name']),
            'suppliers' => DB::table('Supplier')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'name']),
            'invoices' => DB::table('CustomerInvoice')->where('accountBookId', $companyId)->orderByDesc('date')->limit(200)->get(['id', 'number', 'customerId', 'total', 'balance']),
            'bills' => DB::table('SupplierInvoice')->where('accountBookId', $companyId)->orderByDesc('date')->limit(200)->get(['id', 'number', 'supplierId', 'total', 'balance']),
            'taxCodes' => DB::table('TaxCode')->where('accountBookId', $companyId)->where('active', true)->orderBy('code')->get(['id', 'code', 'name', 'rate']),
            'branches' => DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'numberSettings' => DB::table('AtlasFinanceDocumentNumber')->where('accountBookId', $companyId)->whereIn('documentType', ['CN', 'DN'])->get(['documentType', 'branchId', 'editableOnEntry']),
            'today' => now('Asia/Kuala_Lumpur')->toDateString(),
        ]);
    }

    public function store(Request $request, string $kind, DocumentNumber $numbers, GeneralLedgerService $ledger): RedirectResponse
    {
        $this->authorizeFinance($request);
        $isCredit = $this->isCredit($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        $partyKey = $isCredit ? 'customerId' : 'supplierId';
        $partyTable = $isCredit ? 'Customer' : 'Supplier';
        $invoiceTable = $isCredit ? 'CustomerInvoice' : 'SupplierInvoice';
        $headerTable = $isCredit ? 'CreditNote' : 'DebitNote';
        $lineTable = $isCredit ? 'CreditNoteLine' : 'DebitNoteLine';
        $headerId = $isCredit ? 'creditNoteId' : 'debitNoteId';
        $prefix = $isCredit ? 'CN' : 'DN';
        $data = $request->validate([
            $partyKey => ['required', 'string', 'max:80'], 'invoiceId' => ['nullable', 'string', 'max:80'],
            'date' => ['required', 'date_format:Y-m-d'], 'branchId' => ['nullable', 'uuid', Rule::exists('AtlasBranch', 'id')->where('accountBookId', $companyId)->where('active', true)], 'documentNumber' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,79}$/'], 'reason' => ['nullable', 'string', 'max:500'],
            'currency' => ['required', 'string', 'size:3'], 'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'], 'lines.*.description' => ['required', 'string', 'max:500'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'], 'lines.*.unitPrice' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'lines.*.discount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'], 'lines.*.taxCodeId' => ['nullable', 'string', 'max:80'],
        ]);
        $party = DB::table($partyTable)->where('accountBookId', $companyId)->where('id', $data[$partyKey])->where('active', true)->first();
        abort_unless($party, 422, 'Select an active customer or supplier in this company.');
        if (! empty($data['invoiceId'])) {
            $invoice = DB::table($invoiceTable)->where('accountBookId', $companyId)->where('id', $data['invoiceId'])->first();
            abort_unless($invoice && $invoice->{$partyKey} === $party->id, 422, 'The linked invoice must belong to the selected party and company.');
        }

        DB::transaction(function () use ($companyId, $data, $numbers, $isCredit, $partyKey, $partyTable, $headerTable, $lineTable, $headerId, $prefix, $ledger): void {
            $now = now();
            $subtotalCents = 0;
            $taxCents = 0;
            $prepared = [];
            foreach ($data['lines'] as $index => $line) {
                $base = GeneralLedgerService::quantityPriceToCents((string) $line['quantity'], (string) $line['unitPrice']);
                $discount = GeneralLedgerService::toCents((string) ($line['discount'] ?? '0'));
                if ($discount > $base) {
                    throw ValidationException::withMessages(["lines.{$index}.discount" => 'Discount cannot exceed the line value.']);
                }
                $lineSubtotal = $base - $discount;
                $tax = 0;
                if (! empty($line['taxCodeId'])) {
                    $rate = DB::table('TaxCode')->where('accountBookId', $companyId)->where('id', $line['taxCodeId'])->where('active', true)->value('rate');
                    if ($rate === null) {
                        throw ValidationException::withMessages(["lines.{$index}.taxCodeId" => 'Select an active tax code in this company.']);
                    }
                    $tax = GeneralLedgerService::rateOfCents($lineSubtotal, (string) $rate);
                }
                $subtotalCents += $lineSubtotal;
                $taxCents += $tax;
                $prepared[] = ['description' => trim($line['description']), 'quantity' => $line['quantity'], 'unitPrice' => $line['unitPrice'],
                    'discount' => GeneralLedgerService::fromCents($discount), 'taxCodeId' => $line['taxCodeId'] ?? null,
                    'taxAmount' => GeneralLedgerService::fromCents($tax), 'subtotal' => GeneralLedgerService::fromCents($lineSubtotal),
                    'total' => GeneralLedgerService::fromCents($lineSubtotal + $tax), 'lineNo' => $index + 1];
            }
            $id = (string) Str::uuid();
            $totalCents = $subtotalCents + $taxCents;
            $number = $numbers->next($companyId, $prefix, 5, $data['branchId'] ?? null, $data['documentNumber'] ?? null);
            DB::table($headerTable)->insert([
                'id' => $id, 'accountBookId' => $companyId, $partyKey => $data[$partyKey], 'invoiceId' => $data['invoiceId'] ?? null,
                'number' => $number, 'date' => $data['date'], 'reason' => $data['reason'] ?? null,
                'currency' => strtoupper($data['currency']), 'subtotal' => GeneralLedgerService::fromCents($subtotalCents),
                'taxTotal' => GeneralLedgerService::fromCents($taxCents), 'total' => GeneralLedgerService::fromCents($totalCents), 'status' => 'ISSUED',
                ...($isCredit ? ['einvoiceStatus' => 'NOT_SUBMITTED'] : []), 'notes' => $data['notes'] ?? null,
                'createdAt' => $now, 'updatedAt' => $now,
            ]);
            foreach ($prepared as $line) {
                DB::table($lineTable)->insert(['id' => (string) Str::uuid(), $headerId => $id, 'itemId' => null, ...$line]);
            }
            DB::table($partyTable)->where('accountBookId', $companyId)->where('id', $data[$partyKey])
                ->increment('outstanding', GeneralLedgerService::fromCents(($isCredit ? -1 : 1) * $totalCents), ['updatedAt' => $now]);
            $this->postJournal($companyId, $isCredit, $number, $data['date'], $subtotalCents, $taxCents, $totalCents, $ledger, $data['branchId'] ?? null);
        }, 3);

        return back()->with('success', ($isCredit ? 'Credit' : 'Debit').' note issued.');
    }

    public function apply(Request $request, string $kind, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $isCredit = $this->isCredit($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate(['invoiceId' => ['required', 'string', 'max:80']]);
        $noteTable = $isCredit ? 'CreditNote' : 'DebitNote';
        $invoiceTable = $isCredit ? 'CustomerInvoice' : 'SupplierInvoice';
        $partyKey = $isCredit ? 'customerId' : 'supplierId';

        DB::transaction(function () use ($companyId, $id, $data, $isCredit, $noteTable, $invoiceTable, $partyKey): void {
            $note = DB::table($noteTable)->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($note, 404);
            abort_unless($note->status === 'ISSUED', 409, 'Only issued, unapplied notes can be applied.');
            $invoice = DB::table($invoiceTable)->where('accountBookId', $companyId)->where('id', $data['invoiceId'])->lockForUpdate()->first();
            abort_unless($invoice && $invoice->{$partyKey} === $note->{$partyKey}, 422, 'Choose an invoice or bill for the same customer or supplier.');
            abort_unless(! $note->invoiceId || $note->invoiceId === $invoice->id, 422, 'This note is linked to a different invoice or bill.');
            $amountCents = GeneralLedgerService::toCents((string) $note->total);
            $balanceCents = GeneralLedgerService::toCents((string) $invoice->balance);
            abort_if($amountCents <= 0 || ($isCredit && $amountCents > $balanceCents), 422, 'The full note amount must fit within the remaining invoice balance.');

            if ($isCredit) {
                $remaining = max(0, $balanceCents - $amountCents);
                DB::table($invoiceTable)->where('id', $invoice->id)->update([
                    'balance' => GeneralLedgerService::fromCents($remaining), 'status' => $remaining === 0 ? 'PAID' : 'PARTIAL', 'updatedAt' => now(),
                ]);
            } else {
                DB::table($invoiceTable)->where('id', $invoice->id)->update([
                    'balance' => GeneralLedgerService::fromCents($balanceCents + $amountCents), 'status' => 'PARTIAL', 'updatedAt' => now(),
                ]);
            }
            DB::table($noteTable)->where('id', $note->id)->update(['invoiceId' => $invoice->id, 'status' => 'APPLIED', 'updatedAt' => now()]);
        }, 3);

        return back()->with('success', ($isCredit ? 'Credit' : 'Debit').' note applied to the selected document.');
    }

    private function isCredit(string $kind): bool
    {
        abort_unless(in_array($kind, ['credit-notes', 'debit-notes'], true), 404);

        return $kind === 'credit-notes';
    }

    private function postJournal(string $companyId, bool $isCredit, string $number, string $date, int $subtotal, int $tax, int $total, GeneralLedgerService $ledger, ?string $branchId = null): void
    {
        $year = DB::table('FiscalYear')->where('accountBookId', $companyId)->where('startDate', '<=', $date)
            ->where('endDate', '>=', $date)->where('closed', false)->first();
        $codes = $isCredit ? ['1200', '4000', '4100', '2100'] : ['2000', '5000', '2110', '2100'];
        $accounts = DB::table('Account')->where('accountBookId', $companyId)->whereIn('code', $codes)->where('active', true)->get()->keyBy('code');
        $required = $isCredit ? ['1200'] : ['2000', '5000'];
        if (! $year || collect($required)->contains(fn ($code) => ! $accounts->has($code)) || (! $isCredit && ! $accounts->has('2110') && ! $accounts->has('2100'))) {
            throw ValidationException::withMessages(['date' => 'An open fiscal year and the required control accounts are needed to issue this note.']);
        }
        $lines = $isCredit
            ? [['code' => '4100', 'debitCents' => $subtotal, 'creditCents' => 0], ['code' => '1200', 'debitCents' => 0, 'creditCents' => $total]]
            : [['code' => '5000', 'debitCents' => $subtotal, 'creditCents' => 0], ['code' => '2000', 'debitCents' => 0, 'creditCents' => $total]];
        if ($isCredit && ! $accounts->has('4100')) {
            $lines[0]['code'] = '4000';
        }
        if ($tax > 0) {
            $taxCode = $isCredit ? '2100' : ($accounts->has('2110') ? '2110' : '2100');
            if (! $accounts->has($taxCode)) {
                throw ValidationException::withMessages(['date' => 'The tax control account is missing for this note.']);
            }
            array_splice($lines, 1, 0, [['code' => $taxCode, 'debitCents' => $tax, 'creditCents' => 0]]);
        }
        $ledger->post($companyId, $date, 'Auto-posted from '.($isCredit ? 'credit note ' : 'debit note ').$number, $number,
            array_map(fn (array $line): array => ['accountId' => $accounts[$line['code']]->id,
                'debitCents' => $line['debitCents'], 'creditCents' => $line['creditCents'], 'description' => $number], $lines), $branchId);
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
