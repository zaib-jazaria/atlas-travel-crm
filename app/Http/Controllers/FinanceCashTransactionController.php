<?php

namespace App\Http\Controllers;

use App\Services\Finance\GeneralLedgerService;
use App\Support\DocumentNumber;
use App\Support\RecordAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class FinanceCashTransactionController extends Controller
{
    public function paymentIndex(Request $request): Response
    {
        return $this->indexForKind($request, 'PAYMENT');
    }

    public function receiptIndex(Request $request): Response
    {
        return $this->indexForKind($request, 'RECEIPT');
    }

    public function storePayment(Request $request, DocumentNumber $numbers, GeneralLedgerService $ledger): RedirectResponse
    {
        return $this->storeForKind($request, 'PAYMENT', $numbers, $ledger);
    }

    public function storeReceipt(Request $request, DocumentNumber $numbers, GeneralLedgerService $ledger): RedirectResponse
    {
        return $this->storeForKind($request, 'RECEIPT', $numbers, $ledger);
    }

    private function indexForKind(Request $request, string $kind): Response
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $cashAccounts = RecordAccess::table($request, 'BankAccount')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')
            ->get(['id', 'name', 'bankName', 'accountNumber', 'glAccountCode', 'currency']);
        $bankAccountCodes = $cashAccounts->pluck('glAccountCode')->unique()->values()->all();
        $accounts = RecordAccess::table($request, 'Account')->where('accountBookId', $companyId)->where('active', true)
            ->when($bankAccountCodes !== [], fn ($query) => $query->whereNotIn('code', $bankAccountCodes))
            ->whereNotIn('code', ['1200', '2000'])->orderBy('code')->get(['id', 'code', 'name', 'type', 'currency']);
        $transactions = RecordAccess::scope($request, DB::table('AtlasCashTransaction as t'), 'AtlasCashTransaction', 't')
            ->join('BankAccount as b', function ($join): void {
                $join->on('b.id', '=', 't.cashBankAccountId')->on('b.accountBookId', '=', 't.accountBookId');
            })
            ->join('Account as a', function ($join): void {
                $join->on('a.id', '=', 't.counterpartAccountId')->on('a.accountBookId', '=', 't.accountBookId');
            })
            ->where('t.accountBookId', $companyId)->where('t.kind', $kind)
            ->orderByDesc('t.date')->orderByDesc('t.createdAt')->limit(100)
            ->get(['t.id', 't.number', 't.date', 't.amount', 't.description', 't.method', 't.reference', 't.status', 'b.name as cashBankAccountName', 'b.currency', 'a.code as counterpartCode', 'a.name as counterpartName']);

        return Inertia::render('Finance/CashTransactions', [
            'kind' => $kind,
            'cashAccounts' => $cashAccounts,
            'accounts' => $accounts,
            'transactions' => $transactions,
            'today' => now('Asia/Kuala_Lumpur')->toDateString(),
        ]);
    }

    private function storeForKind(Request $request, string $kind, DocumentNumber $numbers, GeneralLedgerService $ledger): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'cashBankAccountId' => ['required', 'uuid'],
            'counterpartAccountId' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'method' => ['required', Rule::in(['CASH', 'BANK', 'CHEQUE', 'CARD', 'EFT', 'OTHER'])],
            'description' => ['required', 'string', 'max:500'],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);
        $amountCents = GeneralLedgerService::toCents((string) $data['amount']);

        DB::transaction(function () use ($companyId, $kind, $data, $amountCents, $numbers, $ledger, $request): void {
            $cashAccount = DB::table('BankAccount')->where('accountBookId', $companyId)->where('id', $data['cashBankAccountId'])
                ->where('active', true)->lockForUpdate()->first();
            abort_unless($cashAccount, 422, 'Select an active cash or bank account in the current company.');
            $linkedAccount = DB::table('Account')->where('accountBookId', $companyId)->where('code', $cashAccount->glAccountCode)
                ->where('active', true)->first();
            abort_unless($linkedAccount, 422, 'The selected cash or bank account must link to an active ledger account.');

            $counterpart = DB::table('Account')->where('accountBookId', $companyId)->where('id', $data['counterpartAccountId'])
                ->where('active', true)->lockForUpdate()->first();
            abort_unless($counterpart, 422, 'Select an active counterpart account in the current company.');
            abort_unless($counterpart->currency === $cashAccount->currency, 422, 'The counterpart ledger account must use the same currency as the cash or bank account.');
            $linkedBankCodes = DB::table('BankAccount')->where('accountBookId', $companyId)->pluck('glAccountCode')->all();
            abort_if(in_array($counterpart->code, $linkedBankCodes, true) || in_array($counterpart->code, ['1200', '2000'], true), 422,
                'Choose a non-bank, non-control account. Use customer or supplier payments for receivable and payable control accounts.');

            $prefix = $kind === 'PAYMENT' ? 'CP' : 'CR';
            $number = $numbers->next($companyId, $prefix, 5);
            $transactionId = (string) Str::uuid();
            $description = trim($data['description']);
            $cashLine = ['accountId' => $linkedAccount->id, 'debitCents' => 0, 'creditCents' => 0, 'description' => $description];
            $counterpartLine = ['accountId' => $counterpart->id, 'debitCents' => 0, 'creditCents' => 0, 'description' => $description];
            if ($kind === 'RECEIPT') {
                $cashLine['debitCents'] = $amountCents;
                $counterpartLine['creditCents'] = $amountCents;
            } else {
                $counterpartLine['debitCents'] = $amountCents;
                $cashLine['creditCents'] = $amountCents;
            }
            $journalId = $ledger->post($companyId, $data['date'], ucfirst(strtolower($kind)).' '.$number,
                $data['reference'] ?? $number, [$cashLine, $counterpartLine]);

            DB::table('AtlasCashTransaction')->insert([
                'id' => $transactionId,
                'accountBookId' => $companyId,
                'kind' => $kind,
                'number' => $number,
                'cashBankAccountId' => $cashAccount->id,
                'counterpartAccountId' => $counterpart->id,
                'journalEntryId' => $journalId,
                'date' => $data['date'],
                'amount' => GeneralLedgerService::fromCents($amountCents),
                'method' => $data['method'],
                'description' => $description,
                'reference' => $data['reference'] ?? null,
                'status' => 'POSTED',
                'createdById' => $request->user()->id,
                'createdAt' => now(),
                'updatedAt' => now(),
            ]);
        }, 3);

        return redirect()->route($kind === 'PAYMENT' ? 'finance.cash-payments' : 'finance.cash-receipts')
            ->with('success', $kind === 'PAYMENT' ? 'Cash payment posted to the general ledger.' : 'Cash receipt posted to the general ledger.');
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
