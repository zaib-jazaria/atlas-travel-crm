<?php

namespace App\Http\Controllers;

use App\Support\DocumentNumber;
use App\Services\Finance\GeneralLedgerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class FinancePaymentController extends Controller
{
    public function create(Request $request, string $kind): InertiaResponse
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        $parties = DB::table($definition['partyTable'])->where('accountBookId', $companyId)->where('active', true)
            ->orderBy('name')->get(['id', 'code', 'name']);
        $documents = DB::table($definition['documentTable'])->where('accountBookId', $companyId)
            ->where('balance', '>', 0)->whereNotIn('status', ['VOID', 'CANCELLED'])
            ->orderBy('date')->get(['id', 'number', 'date', 'dueDate', 'balance', $definition['partyKey']]);

        return Inertia::render('Finance/PaymentForm', [
            'kind' => $kind, 'parties' => $parties, 'documents' => $documents,
            'branches' => DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'numberSettings' => DB::table('AtlasFinanceDocumentNumber')->where('accountBookId', $companyId)->where('documentType', $kind === 'customer' ? 'RCP' : 'PAY')->get(['branchId', 'editableOnEntry']),
            'today' => now('Asia/Kuala_Lumpur')->toDateString(),
        ]);
    }

    public function store(Request $request, string $kind, DocumentNumber $numbers, GeneralLedgerService $ledger): RedirectResponse
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'partyId' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'branchId' => ['nullable', 'uuid', Rule::exists('AtlasBranch', 'id')->where('accountBookId', $companyId)->where('active', true)],
            'documentNumber' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,79}$/'],
            'method' => ['required', Rule::in(['CASH', 'BANK', 'CHEQUE', 'CARD', 'EFT', 'OTHER'])],
            'reference' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:1000'],
            'documentId' => ['nullable', 'uuid'],
        ]);
        $amountCents = GeneralLedgerService::toCents((string) $data['amount']);
        $amount = GeneralLedgerService::fromCents($amountCents);
        $paymentId = DB::transaction(function () use ($companyId, $kind, $definition, $data, $amountCents, $amount, $numbers, $ledger): string {
            $party = DB::table($definition['partyTable'])->where('accountBookId', $companyId)
                ->where('id', $data['partyId'])->lockForUpdate()->first();
            abort_unless($party, 404);
            $document = null;
            if (! empty($data['documentId'])) {
                $document = DB::table($definition['documentTable'])->where('accountBookId', $companyId)
                    ->where('id', $data['documentId'])->where($definition['partyKey'], $party->id)
                    ->lockForUpdate()->first();
                abort_unless($document && GeneralLedgerService::toCents((string) $document->balance) >= $amountCents, 422);
            }
            $number = $numbers->next($companyId, $definition['prefix'], 5, $data['branchId'] ?? null, $data['documentNumber'] ?? null);
            $paymentId = (string) Str::uuid();
            $now = now();
            DB::table($definition['paymentTable'])->insert([
                'id' => $paymentId, 'accountBookId' => $companyId, 'number' => $number,
                $definition['partyKey'] => $party->id, 'date' => $data['date'], 'amount' => $amount,
                'method' => $data['method'], 'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null, 'status' => 'POSTED', 'journalId' => null,
                'createdAt' => $now, 'updatedAt' => $now,
            ]);
            if ($document) {
                DB::table($definition['applicationTable'])->insert(['id' => (string) Str::uuid(),
                    'paymentId' => $paymentId, 'invoiceId' => $document->id, 'amount' => $amount, 'createdAt' => $now]);
                $newPaidCents = GeneralLedgerService::toCents((string) $document->paid) + $amountCents;
                $adjustmentsCents = $kind === 'customer'
                    ? DB::table('CreditNote')->where('accountBookId', $companyId)->where('invoiceId', $document->id)->where('status', 'APPLIED')->pluck('total')->reduce(fn (int $sum, mixed $total): int => $sum + GeneralLedgerService::toCents((string) $total), 0)
                    : DB::table('DebitNote')->where('accountBookId', $companyId)->where('invoiceId', $document->id)->where('status', 'APPLIED')->pluck('total')->reduce(fn (int $sum, mixed $total): int => $sum + GeneralLedgerService::toCents((string) $total), 0);
                $balanceCents = GeneralLedgerService::toCents((string) $document->total) - $newPaidCents + ($kind === 'supplier' ? $adjustmentsCents : -$adjustmentsCents);
                DB::table($definition['documentTable'])->where('id', $document->id)->update([
                    'paid' => GeneralLedgerService::fromCents($newPaidCents), 'balance' => GeneralLedgerService::fromCents(max(0, $balanceCents)),
                    'status' => $balanceCents <= 0 ? 'PAID' : 'PARTIAL', 'updatedAt' => $now,
                ]);
                DB::table($definition['partyTable'])->where('id', $party->id)->decrement('outstanding', $amount, ['updatedAt' => $now]);
            }
            $cashAccount = DB::table('Account')->where('accountBookId', $companyId)->whereIn('code', ['1100', '1000'])
                ->orderByRaw("CASE WHEN code = '1100' THEN 0 ELSE 1 END")->first();
            $counterCode = $kind === 'customer' ? ($document ? '1200' : '2200') : '2000';
            $counterAccount = DB::table('Account')->where('accountBookId', $companyId)->where('code', $counterCode)->first();
            abort_unless($cashAccount && $counterAccount, 422, 'Payment control accounts are required.');
            $journalLines = $kind === 'customer'
                ? [['accountId' => $cashAccount->id, 'debitCents' => $amountCents, 'creditCents' => 0], ['accountId' => $counterAccount->id, 'debitCents' => 0, 'creditCents' => $amountCents]]
                : [['accountId' => $counterAccount->id, 'debitCents' => $amountCents, 'creditCents' => 0], ['accountId' => $cashAccount->id, 'debitCents' => 0, 'creditCents' => $amountCents]];
            $journalId = $ledger->post($companyId, $data['date'], ($kind === 'customer' ? 'Customer receipt ' : 'Supplier payment ').$number, $number,
                array_map(fn (array $line): array => [...$line, 'description' => $number], $journalLines), $data['branchId'] ?? null);
            DB::table($definition['paymentTable'])->where('id', $paymentId)->update(['journalId' => $journalId, 'updatedAt' => $now]);

            return $paymentId;
        }, 3);

        return redirect()->route('finance.documents.show', ['kind' => $definition['resource'], 'id' => $paymentId])
            ->with('success', 'Payment recorded and posted to the ledger.');
    }

    public function updateDetails(Request $request, string $kind, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $definition = $this->definition($kind);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'method' => ['required', Rule::in(['CASH', 'BANK', 'CHEQUE', 'CARD', 'EFT', 'OTHER'])], 'reference' => ['nullable', 'string', 'max:120'], 'notes' => ['nullable', 'string', 'max:1000']]);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($companyId, $definition, $id, $data): void {
            $payment = DB::table($definition['paymentTable'])->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($payment, 404);
            abort_unless($payment->status === 'POSTED' && $payment->journalId, 409, 'Only posted payments with a ledger entry can be edited.');
            $fiscalYear = DB::table('FiscalYear')->where('accountBookId', $companyId)->where('startDate', '<=', $data['date'])->where('endDate', '>=', $data['date'])->where('closed', false)->first();
            abort_unless($fiscalYear, 422, 'The new payment date must fall in an open fiscal year.');
            $journal = DB::table('JournalEntry')->where('accountBookId', $companyId)->where('id', $payment->journalId)->where('status', 'POSTED')->first();
            abort_unless($journal, 409, 'The linked ledger entry is not editable.');
            $now = now();
            DB::table($definition['paymentTable'])->where('id', $id)->update(['date' => $data['date'], 'method' => $data['method'], 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null, 'updatedAt' => $now]);
            DB::table('JournalEntry')->where('id', $journal->id)->update(['date' => $data['date'], 'fiscalYearId' => $fiscalYear->id, 'reference' => $data['reference'] ?? $payment->number, 'updatedAt' => $now]);
        }, 3);

        return back()->with('success', 'Payment details and linked ledger date updated. Amount and allocation are preserved.');
    }

    private function definition(string $kind): array
    {
        return match ($kind) {
            'customer' => ['partyTable' => 'Customer', 'partyKey' => 'customerId', 'documentTable' => 'CustomerInvoice',
                'paymentTable' => 'CustomerPayment', 'applicationTable' => 'CustomerPaymentApplication', 'prefix' => 'RCP', 'resource' => 'receipts'],
            'supplier' => ['partyTable' => 'Supplier', 'partyKey' => 'supplierId', 'documentTable' => 'SupplierInvoice',
                'paymentTable' => 'SupplierPayment', 'applicationTable' => 'SupplierPaymentApplication', 'prefix' => 'PAY', 'resource' => 'supplier-payments'],
            default => abort(404),
        };
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
