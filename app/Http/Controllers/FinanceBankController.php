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

class FinanceBankController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $accounts = DB::table('BankAccount')->where('accountBookId', $companyId)->orderBy('name')->get();
        $ledgerCodes = DB::table('Account')->where('accountBookId', $companyId)->orderBy('code')->get(['code', 'name', 'currency', 'active']);

        return Inertia::render('Finance/Banks', ['accounts' => $accounts, 'ledgerCodes' => $ledgerCodes]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('BankAccount', 'name')->where('accountBookId', $companyId)],
            'bankName' => ['nullable', 'string', 'max:120'], 'accountNumber' => ['nullable', 'string', 'max:80'],
            'glAccountCode' => ['required', 'string', 'max:40'], 'currency' => ['required', 'string', 'size:3'],
            'openingBalance' => ['required', 'numeric', 'decimal:0,2'],
        ]);
        abort_unless(DB::table('Account')->where('accountBookId', $companyId)->where('code', $data['glAccountCode'])->where('active', true)->exists(), 422, 'Select an active GL account from this company.');
        DB::table('BankAccount')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId, ...$data, 'active' => true, 'createdAt' => now(), 'updatedAt' => now()]);

        return back()->with('success', 'Bank account added.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $account = DB::table('BankAccount')->where('accountBookId', $companyId)->where('id', $id)->first();
        abort_unless($account, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('BankAccount', 'name')->where('accountBookId', $companyId)->ignore($id)],
            'bankName' => ['nullable', 'string', 'max:120'], 'accountNumber' => ['nullable', 'string', 'max:80'],
            'glAccountCode' => ['required', 'string', 'max:40'], 'currency' => ['required', 'string', 'size:3'],
            'openingBalance' => ['required', 'numeric', 'decimal:0,2'], 'active' => ['required', 'boolean'],
        ]);
        abort_unless(DB::table('Account')->where('accountBookId', $companyId)->where('code', $data['glAccountCode'])->where('active', true)->exists(), 422, 'Select an active GL account from this company.');
        DB::table('BankAccount')->where('id', $id)->update([...$data, 'updatedAt' => now()]);

        return back()->with('success', 'Bank account updated.');
    }

    public function reconciliation(Request $request, string $id): Response
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $bank = DB::table('BankAccount')->where('accountBookId', $companyId)->where('id', $id)->first();
        abort_unless($bank, 404);
        $account = DB::table('Account')->where('accountBookId', $companyId)->where('code', $bank->glAccountCode)->first();
        $movement = $account ? (string) DB::table('JournalLine as l')->join('JournalEntry as j', 'j.id', '=', 'l.journalId')
            ->where('l.accountId', $account->id)->where('j.accountBookId', $companyId)->where('j.status', 'POSTED')
            ->sum(DB::raw('l.debit - l.credit')) : '0.00';
        $lines = $account ? DB::table('JournalLine as l')->join('JournalEntry as j', 'j.id', '=', 'l.journalId')
            ->where('l.accountId', $account->id)->where('j.accountBookId', $companyId)->where('j.status', 'POSTED')
            ->orderByDesc('j.date')->orderByDesc('j.number')->limit(200)
            ->get(['l.id', 'j.date', 'j.number as journalNumber', 'j.description as journalDescription', 'l.description as lineDescription', 'l.debit', 'l.credit']) : collect();
        $reconciliations = DB::table('BankReconciliation')->where('accountBookId', $companyId)->where('bankAccountId', $id)->orderByDesc('statementDate')->limit(50)->get();
        $selectedId = (string) $request->query('reconciliation', $reconciliations->first()?->id ?? '');
        $selected = $selectedId !== '' ? $reconciliations->firstWhere('id', $selectedId) : null;
        $statementLines = $selected ? DB::table('BankStatementLine')->where('reconciliationId', $selected->id)->orderBy('transactionDate')->get() : collect();
        $matchCandidates = $account ? DB::table('JournalLine as l')->join('JournalEntry as j', 'j.id', '=', 'l.journalId')
            ->where('l.accountId', $account->id)->where('j.accountBookId', $companyId)->where('j.status', 'POSTED')
            ->orderByDesc('j.date')->limit(1000)->get(['l.id', 'j.date', 'j.number as journalNumber', 'j.description', 'l.debit', 'l.credit']) : collect();

        return Inertia::render('Finance/BankReconciliation', [
            'bank' => $bank, 'ledgerAccount' => $account,
            'openingBalance' => (string) $bank->openingBalance,
            'glBalance' => GeneralLedgerService::fromCents(GeneralLedgerService::toSignedCents((string) $bank->openingBalance)
                + GeneralLedgerService::toSignedCents($movement)),
            'lines' => $lines->map(fn ($line) => [...(array) $line, 'description' => $line->lineDescription ?: $line->journalDescription]),
            'reconciliations' => $reconciliations, 'selectedReconciliation' => $selected,
            'statementLines' => $statementLines, 'matchCandidates' => $matchCandidates,
        ]);
    }

    public function importStatement(Request $request, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $bank = DB::table('BankAccount')->where('accountBookId', $companyId)->where('id', $id)->first();
        abort_unless($bank, 404);
        $data = $request->validate(['statementDate' => ['required', 'date_format:Y-m-d'], 'statementBalance' => ['required', 'numeric', 'decimal:0,2'], 'statement' => ['required', 'file', 'max:10240', 'mimes:csv,txt']]);
        $handle = fopen($data['statement']->getRealPath(), 'rb');
        abort_unless($handle, 422, 'Unable to read statement file.');
        $header = fgetcsv($handle);
        $expected = ['date', 'description', 'amount', 'reference'];
        abort_unless($header && array_map(fn ($h) => strtolower(trim((string) $h)), $header) === $expected, 422, 'CSV columns must be date, description, amount, reference in this order.');
        $rows = [];
        while (($cells = fgetcsv($handle)) !== false) {
            if (count($cells) !== 4 || count($rows) >= 5000) {
                fclose($handle);
                abort(422, 'Statement rows must have four columns and contain no more than 5,000 transactions.');
            }
            [$date, $description, $amount, $reference] = $cells;
            if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! strtotime($date) || trim((string) $description) === '' || ! is_numeric($amount) || ! preg_match('/^-?\d+(\.\d{1,2})?$/', (string) $amount)) {
                fclose($handle);
                abort(422, 'Each statement row needs an ISO date, description, signed amount and optional reference.');
            }
            $rows[] = ['transactionDate' => $date, 'description' => trim($description), 'amount' => GeneralLedgerService::fromCents(GeneralLedgerService::toSignedCents((string) $amount)), 'reference' => trim((string) $reference) ?: null];
        }
        fclose($handle);
        abort_if(count($rows) === 0, 422, 'The statement has no transactions.');
        DB::transaction(function () use ($companyId, $bank, $data, $rows, $request): void {
            $id = (string) Str::uuid();
            DB::table('BankReconciliation')->insert(['id' => $id, 'accountBookId' => $companyId, 'bankAccountId' => $bank->id,
                'statementDate' => $data['statementDate'], 'statementBalance' => GeneralLedgerService::fromCents(GeneralLedgerService::toSignedCents((string) $data['statementBalance'])), 'status' => 'DRAFT',
                'createdById' => $request->user()->id, 'createdAt' => now(), 'updatedAt' => now()]);
            foreach ($rows as $row) {
                DB::table('BankStatementLine')->insert(['id' => (string) Str::uuid(), 'reconciliationId' => $id, ...$row, 'createdAt' => now()]);
            }
        });

        return redirect()->route('finance.banks.reconcile', ['id' => $bank->id])->with('success', 'Statement imported. Match each row to a posted ledger entry.');
    }

    public function matchStatementLine(Request $request, string $reconciliationId, string $lineId): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate(['journalLineId' => ['required', 'string', 'max:80']]);
        $reconciliation = DB::table('BankReconciliation')->where('accountBookId', $companyId)->where('id', $reconciliationId)->first();
        abort_unless($reconciliation, 404);
        abort_if($reconciliation->status !== 'DRAFT', 409, 'Completed reconciliations are locked.');
        $line = DB::table('BankStatementLine')->where('reconciliationId', $reconciliationId)->where('id', $lineId)->first();
        abort_unless($line, 404);
        $bank = DB::table('BankAccount')->where('accountBookId', $companyId)->where('id', $reconciliation->bankAccountId)->firstOrFail();
        $account = DB::table('Account')->where('accountBookId', $companyId)->where('code', $bank->glAccountCode)->first();
        $ledger = $account ? DB::table('JournalLine as l')->join('JournalEntry as j', 'j.id', '=', 'l.journalId')->where('l.id', $data['journalLineId'])
            ->where('l.accountId', $account->id)->where('j.accountBookId', $companyId)->where('j.status', 'POSTED')->first(['l.*', 'j.date']) : null;
        abort_unless($ledger, 422, 'Choose a posted entry for this bank account.');
        $ledgerCents = GeneralLedgerService::toCents((string) $ledger->debit) - GeneralLedgerService::toCents((string) $ledger->credit);
        abort_if($ledgerCents !== GeneralLedgerService::toSignedCents((string) $line->amount), 422, 'Statement amount does not match the ledger entry.');
        abort_if(DB::table('BankStatementLine')->where('reconciliationId', $reconciliationId)->where('matchedJournalLineId', $ledger->id)->where('id', '!=', $lineId)->exists(), 422, 'This ledger entry is already matched.');
        DB::table('BankStatementLine')->where('id', $lineId)->update(['matchedJournalLineId' => $ledger->id, 'matchedAt' => now()]);

        return back()->with('success', 'Statement row matched.');
    }

    public function completeReconciliation(Request $request, string $reconciliationId): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $updated = DB::table('BankReconciliation')->where('accountBookId', $companyId)->where('id', $reconciliationId)
            ->where('status', 'DRAFT')->whereExists(function ($query) {
                $query->selectRaw('1')->from('BankStatementLine')->whereColumn('BankStatementLine.reconciliationId', 'BankReconciliation.id')
                    ->whereNull('BankStatementLine.matchedJournalLineId');
            })->doesntExist();
        $reconciliation = DB::table('BankReconciliation')->where('accountBookId', $companyId)->where('id', $reconciliationId)->first();
        abort_unless($reconciliation, 404);
        abort_if($reconciliation->status !== 'DRAFT', 409, 'Reconciliation is already completed.');
        abort_unless(DB::table('BankStatementLine')->where('reconciliationId', $reconciliationId)->exists(), 422, 'Import at least one statement row before completing reconciliation.');
        abort_unless($updated, 422, 'Match every statement row before completing reconciliation.');
        DB::table('BankReconciliation')->where('id', $reconciliationId)->update(['status' => 'COMPLETED', 'updatedAt' => now()]);

        return back()->with('success', 'Reconciliation completed and locked.');
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
