<?php

namespace App\Http\Controllers;

use App\Support\DocumentNumber;
use App\Services\Finance\GeneralLedgerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class FinanceLedgerController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeFinance($request);
        return Inertia::render('Finance/Journals', $this->journalPageData($request));
    }

    public function chartOfAccounts(Request $request): Response
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $accounts = DB::table('Account')->where('accountBookId', $companyId)->orderBy('code')->get(['id', 'code', 'name', 'type', 'currency', 'active']);

        return Inertia::render('Finance/ChartOfAccounts', ['accounts' => $accounts]);
    }

    public function openingBalances(Request $request): Response
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $accounts = DB::table('Account')->where('accountBookId', $companyId)->where('active', true)->orderBy('code')->get(['id', 'code', 'name', 'type']);
        $fiscalYears = DB::table('FiscalYear')->where('accountBookId', $companyId)->where('closed', false)->orderByDesc('year')->get(['year', 'startDate', 'endDate']);

        $branches = DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name']);
        $numberSettings = DB::table('AtlasFinanceDocumentNumber')->where('accountBookId', $companyId)->where('documentType', 'JV')->get(['branchId', 'editableOnEntry']);
        return Inertia::render('Finance/OpeningBalances', ['accounts' => $accounts, 'fiscalYears' => $fiscalYears, 'branches' => $branches]);
    }

    public function storeOpeningBalances(Request $request, GeneralLedgerService $ledger): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'equityAccountId' => ['required', 'uuid'],
            'branchId' => ['nullable', 'uuid', Rule::exists('AtlasBranch', 'id')->where('accountBookId', $companyId)->where('active', true)],
            'lines' => ['required', 'array', 'min:1', 'max:100'], 'lines.*.accountId' => ['required', 'uuid'],
            'lines.*.side' => ['required', Rule::in(['debit', 'credit'])],
            'lines.*.amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
        ]);
        $equity = DB::table('Account')->where('accountBookId', $companyId)->where('id', $data['equityAccountId'])
            ->where('active', true)->where('type', 'EQUITY')->first();
        abort_unless($equity, 422, 'Select an active equity account for the balancing opening entry.');
        $lines = [];
        $debitCents = 0;
        $creditCents = 0;
        foreach ($data['lines'] as $index => $line) {
            abort_if($line['accountId'] === $equity->id, 422, 'Use the balancing equity account only in the dedicated field.');
            $account = DB::table('Account')->where('accountBookId', $companyId)->where('id', $line['accountId'])->where('active', true)->first();
            abort_unless($account, 422, "Opening balance line ".($index + 1)." must use an active account in this company.");
            $amount = GeneralLedgerService::toCents((string) $line['amount']);
            $debit = $line['side'] === 'debit' ? $amount : 0;
            $credit = $line['side'] === 'credit' ? $amount : 0;
            $debitCents += $debit;
            $creditCents += $credit;
            $lines[] = ['accountId' => $account->id, 'debitCents' => $debit, 'creditCents' => $credit, 'description' => 'Opening balance · '.$account->code];
        }
        if ($debitCents > $creditCents) {
            $lines[] = ['accountId' => $equity->id, 'debitCents' => 0, 'creditCents' => $debitCents - $creditCents, 'description' => 'Opening balance offset'];
        } elseif ($creditCents > $debitCents) {
            $lines[] = ['accountId' => $equity->id, 'debitCents' => $creditCents - $debitCents, 'creditCents' => 0, 'description' => 'Opening balance offset'];
        }
        $ledger->post($companyId, $data['date'], 'Opening balances', 'OPENING-BALANCE', $lines, $data['branchId'] ?? null);

        return back()->with('success', 'Opening balances posted as a balanced, auditable journal.');
    }

    /** @return array<string, mixed> */
    private function journalPageData(Request $request): array
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $accounts = DB::table('Account')->where('accountBookId', $companyId)->orderBy('code')->get(['id', 'code', 'name', 'type', 'currency', 'active']);
        $branches = DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name']);
        $fiscalYears = DB::table('FiscalYear')->where('accountBookId', $companyId)->orderByDesc('year')->get(['id', 'year', 'startDate', 'endDate', 'closed']);
        $journals = DB::table('JournalEntry')->where('accountBookId', $companyId)->orderByDesc('date')->orderByDesc('number')->limit(50)->get();
        $journalIds = $journals->pluck('id');
        $lines = DB::table('JournalLine as l')->join('Account as a', 'a.id', '=', 'l.accountId')->whereIn('l.journalId', $journalIds)->orderBy('a.code')->get(['l.journalId', 'a.code as accountCode', 'a.name as accountName', 'l.description', 'l.debit', 'l.credit'])->groupBy('journalId');
        $trialBalance = DB::table('Account as a')->leftJoin('JournalLine as l', 'l.accountId', '=', 'a.id')->leftJoin('JournalEntry as j', function ($join) use ($companyId) {
            $join->on('j.id', '=', 'l.journalId')->where('j.accountBookId', '=', $companyId)->where('j.status', '=', 'POSTED');
        })->where('a.accountBookId', $companyId)->where('a.active', true)->groupBy('a.id', 'a.code', 'a.name', 'a.type')->orderBy('a.code')->get(['a.id', 'a.code', 'a.name', 'a.type', DB::raw('COALESCE(SUM(CASE WHEN j.id IS NOT NULL THEN l.debit ELSE 0 END),0) as debit'), DB::raw('COALESCE(SUM(CASE WHEN j.id IS NOT NULL THEN l.credit ELSE 0 END),0) as credit')]);
        foreach ($journals as $journal) {
            $journal->lines = $lines->get($journal->id, collect())->values();
        }

        return ['accounts' => $accounts, 'branches' => $branches, 'numberSettings' => $numberSettings, 'journals' => $journals, 'fiscalYears' => $fiscalYears, 'trialBalance' => $trialBalance];
    }

    public function storeAccount(Request $request): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate(['code' => ['required', 'string', 'max:40', Rule::unique('Account', 'code')->where('accountBookId', $companyId)], 'name' => ['required', 'string', 'max:160'], 'type' => ['required', Rule::in(['ASSET', 'LIABILITY', 'EQUITY', 'REVENUE', 'EXPENSE'])], 'currency' => ['required', 'string', 'size:3']]);
        DB::table('Account')->insert(['id' => (string) Str::uuid(), 'accountBookId' => $companyId, ...$data, 'parentId' => null, 'taxCodeId' => null, 'active' => true, 'createdAt' => now(), 'updatedAt' => now()]);

        return back()->with('success', 'Account added to the chart of accounts.');
    }

    public function updateAccount(Request $request, string $id): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $account = DB::table('Account')->where('accountBookId', $companyId)->where('id', $id)->first();
        abort_unless($account, 404);
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'active' => ['required', 'boolean']]);
        abort_if(! $data['active'] && DB::table('JournalLine')->where('accountId', $id)->exists(), 409, 'Accounts used in ledger history must remain active; mark them inactive only after migration of their postings.');
        DB::table('Account')->where('id', $id)->update([...$data, 'updatedAt' => now()]);

        return back()->with('success', 'Account updated.');
    }

    public function storeJournal(Request $request, GeneralLedgerService $ledger): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'description' => ['required', 'string', 'max:500'], 'reference' => ['nullable', 'string', 'max:120'], 'branchId' => ['nullable', 'uuid', Rule::exists('AtlasBranch', 'id')->where('accountBookId', $companyId)->where('active', true)], 'documentNumber' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]{0,79}$/'], 'lines' => ['required', 'array', 'min:2', 'max:100'], 'lines.*.accountId' => ['required', 'uuid'], 'lines.*.debit' => ['required', 'numeric', 'min:0', 'decimal:0,2'], 'lines.*.credit' => ['required', 'numeric', 'min:0', 'decimal:0,2'], 'lines.*.description' => ['nullable', 'string', 'max:300']]);
        $lines = [];
        foreach ($data['lines'] as $index => $line) {
            $debit = GeneralLedgerService::toCents((string) $line['debit']);
            $credit = GeneralLedgerService::toCents((string) $line['credit']);
            if (($debit > 0) === ($credit > 0)) {
                throw ValidationException::withMessages(["lines.{$index}.debit" => 'Each journal line must have a debit or a credit, but not both.']);
            }
            $lines[] = ['accountId' => $line['accountId'], 'debitCents' => $debit,
                'creditCents' => $credit, 'description' => $line['description'] ?? null];
        }
        $ledger->post($companyId, $data['date'], $data['description'], $data['reference'] ?? null, $lines, $data['branchId'] ?? null, $data['documentNumber'] ?? null);

        return back()->with('success', 'Balanced journal posted.');
    }

    public function reverseJournal(Request $request, string $id, DocumentNumber $numbers): RedirectResponse
    {
        $this->authorizeFinance($request);
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'reason' => ['required', 'string', 'max:500']]);
        $companyId = $request->attributes->get('atlas.company')->id;
        DB::transaction(function () use ($id, $data, $companyId, $numbers): void {
            $original = DB::table('JournalEntry')->where('accountBookId', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($original, 404);
            abort_unless($original->status === 'POSTED', 409, 'Only a posted journal can be reversed.');
            $year = DB::table('FiscalYear')->where('accountBookId', $companyId)->where('startDate', '<=', $data['date'])->where('endDate', '>=', $data['date'])->where('closed', false)->first();
            abort_unless($year, 422, 'The reversal date must be in an open fiscal year.');
            $originalLines = DB::table('JournalLine')->where('journalId', $id)->get();
            abort_if($originalLines->count() < 2, 409, 'The original journal has no valid posting lines.');
            $reversalId = (string) Str::uuid();
            $now = now();
            $number = $numbers->next($companyId, 'JV', 4);
            DB::table('JournalEntry')->insert(['id' => $reversalId, 'accountBookId' => $companyId, 'number' => $number, 'fiscalYearId' => $year->id, 'date' => $data['date'], 'description' => 'Reversal of '.$original->number.': '.$data['reason'], 'reference' => $original->number, 'status' => 'POSTED', 'totalDebit' => $original->totalDebit, 'totalCredit' => $original->totalCredit, 'createdAt' => $now, 'updatedAt' => $now]);
            foreach ($originalLines as $line) {
                DB::table('JournalLine')->insert(['id' => (string) Str::uuid(), 'journalId' => $reversalId, 'accountId' => $line->accountId, 'description' => 'Reversal: '.($line->description ?? $original->number), 'debit' => $line->credit, 'credit' => $line->debit]);
            }
            DB::table('JournalEntry')->where('id', $id)->update(['status' => 'REVERSED', 'updatedAt' => $now]);
        }, 3);

        return back()->with('success', 'Journal reversed with a separate posted entry.');
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
        Gate::authorize('manage-financial-ledger');
    }
}
