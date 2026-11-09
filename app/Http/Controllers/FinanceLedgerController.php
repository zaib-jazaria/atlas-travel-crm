<?php

namespace App\Http\Controllers;

use App\Services\Finance\GeneralLedgerService;
use App\Support\DocumentNumber;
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
        $banks = DB::table('BankAccount')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'name', 'bankName', 'glAccountCode', 'currency', 'openingBalance']);
        $fiscalYears = DB::table('FiscalYear')->where('accountBookId', $companyId)->where('closed', false)->orderByDesc('year')->get(['year', 'startDate', 'endDate']);

        $branches = DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name']);

        return Inertia::render('Finance/OpeningBalances', [
            'accounts' => $accounts,
            'banks' => $banks,
            'fiscalYears' => $fiscalYears,
            'branches' => $branches,
            'baseCurrency' => (string) ($request->attributes->get('atlas.company')->baseCurrency ?? 'MYR'),
        ]);
    }

    public function storeOpeningBalances(Request $request, GeneralLedgerService $ledger): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'description' => ['required', 'string', 'max:500'],
            'reference' => ['nullable', 'string', 'max:120'],
            'branchId' => ['nullable', 'uuid', Rule::exists('AtlasBranch', 'id')->where('accountBookId', $companyId)->where('active', true)],
            'accounts' => ['present', 'array', 'max:500'],
            'accounts.*.accountId' => ['required', 'uuid'],
            'accounts.*.debit' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'accounts.*.credit' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'banks' => ['present', 'array', 'max:100'],
            'banks.*.bankId' => ['required', 'uuid'],
            'banks.*.debit' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'banks.*.credit' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'banks.*.rate' => ['required', 'numeric', 'gt:0', 'decimal:0,8'],
        ]);
        $lines = [];
        $bankBalances = [];
        foreach ($data['accounts'] as $index => $line) {
            $debitText = trim((string) ($line['debit'] ?? '')) ?: '0';
            $creditText = trim((string) ($line['credit'] ?? '')) ?: '0';
            $debit = GeneralLedgerService::toCents($debitText);
            $credit = GeneralLedgerService::toCents($creditText);
            abort_if($debit > 0 && $credit > 0, 422, 'Each account row can contain a debit or a credit, not both.');
            if ($debit === 0 && $credit === 0) {
                continue;
            }
            $account = DB::table('Account')->where('accountBookId', $companyId)->where('id', $line['accountId'])->where('active', true)->first();
            abort_unless($account, 422, 'Opening balance account row '.($index + 1).' must use an active account in this company.');
            $lines[] = ['accountId' => $account->id, 'debitCents' => $debit, 'creditCents' => $credit, 'description' => 'Opening balance · '.$account->code];
        }

        foreach ($data['banks'] as $index => $line) {
            $debit = GeneralLedgerService::toCents(trim((string) ($line['debit'] ?? '')) ?: '0');
            $credit = GeneralLedgerService::toCents(trim((string) ($line['credit'] ?? '')) ?: '0');
            abort_if($debit > 0 && $credit > 0, 422, 'Each bank row can contain a debit or a credit, not both.');
            if ($debit === 0 && $credit === 0) {
                continue;
            }
            $bank = DB::table('BankAccount')->where('accountBookId', $companyId)->where('id', $line['bankId'])->where('active', true)->first();
            abort_unless($bank, 422, 'Opening balance bank row '.($index + 1).' must use an active bank account in this company.');
            $account = DB::table('Account')->where('accountBookId', $companyId)->where('code', $bank->glAccountCode)->where('active', true)->first();
            abort_unless($account, 422, 'The bank row is linked to a missing or inactive ledger account.');
            $rate = (string) $line['rate'];
            $baseDebit = GeneralLedgerService::rateOfCents($debit, $rate);
            $baseCredit = GeneralLedgerService::rateOfCents($credit, $rate);
            $lines[] = ['accountId' => $account->id, 'debitCents' => $baseDebit, 'creditCents' => $baseCredit, 'description' => 'Opening bank balance · '.$bank->name];
            $bankBalances[] = $bank->id;
        }

        abort_if(count($lines) < 2, 422, 'Enter opening balances for at least two ledger lines.');
        DB::transaction(function () use ($ledger, $companyId, $data, $lines, $bankBalances): void {
            $ledger->post($companyId, $data['date'], $data['description'], $data['reference'] ?: 'Opening Balance', $lines, $data['branchId'] ?? null);
            if ($bankBalances !== []) {
                DB::table('BankAccount')->where('accountBookId', $companyId)->whereIn('id', $bankBalances)->update(['openingBalance' => 0, 'updatedAt' => now()]);
            }
        });

        return back()->with('success', 'Opening balances posted as a balanced, auditable journal.');
    }

    /** @return array<string, mixed> */
    private function journalPageData(Request $request): array
    {
        $companyId = $request->attributes->get('atlas.company')->id;
        $accounts = DB::table('Account')->where('accountBookId', $companyId)->orderBy('code')->get(['id', 'code', 'name', 'type', 'currency', 'active']);
        $branches = DB::table('AtlasBranch')->where('accountBookId', $companyId)->where('active', true)->orderBy('name')->get(['id', 'code', 'name']);
        $numberSettings = DB::table('AtlasFinanceDocumentNumber')->where('accountBookId', $companyId)->where('documentType', 'JV')->get(['branchId', 'editableOnEntry']);
        $fiscalYears = DB::table('FiscalYear')->where('accountBookId', $companyId)->orderByDesc('year')->get(['id', 'year', 'startDate', 'endDate', 'closed']);
        $dateMode = (string) $request->query('dateMode', 'all');
        if (! in_array($dateMode, ['all', 'custom', 'month', 'year'], true)) {
            $dateMode = 'all';
        }
        $from = $dateMode === 'custom' ? $request->query('from') : null;
        $to = $dateMode === 'custom' ? $request->query('to') : null;
        if ($dateMode === 'month') {
            $from = now('Asia/Kuala_Lumpur')->startOfMonth()->toDateString();
            $to = now('Asia/Kuala_Lumpur')->toDateString();
        } elseif ($dateMode === 'year') {
            $from = now('Asia/Kuala_Lumpur')->startOfYear()->toDateString();
            $to = now('Asia/Kuala_Lumpur')->toDateString();
        }
        if (! is_string($from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $from = null;
        }
        if (! is_string($to) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $to = null;
        }
        $documentNumber = trim((string) $request->query('documentNumber', ''));
        $sortBy = (string) $request->query('sortBy', 'date');
        if (! in_array($sortBy, ['date', 'number', 'amount'], true)) {
            $sortBy = 'date';
        }
        $descending = $request->boolean('descending', true);

        $journalQuery = DB::table('JournalEntry')->where('accountBookId', $companyId)
            ->when($from, fn ($query) => $query->whereDate('date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('date', '<=', $to))
            ->when($documentNumber !== '', fn ($query) => $query->whereRaw('LOWER(number) LIKE ?', ['%'.mb_strtolower($documentNumber).'%']));
        $sortColumn = match ($sortBy) {
            'number' => 'number',
            'amount' => 'totalDebit',
            default => 'date',
        };
        $journals = $journalQuery->orderBy($sortColumn, $descending ? 'desc' : 'asc')
            ->orderBy('number', $descending ? 'desc' : 'asc')->paginate(15)->withQueryString();
        $journalIds = $journals->getCollection()->pluck('id');
        $lines = DB::table('JournalLine as l')->join('Account as a', 'a.id', '=', 'l.accountId')->where('a.accountBookId', $companyId)->whereIn('l.journalId', $journalIds)->orderBy('a.code')->get(['l.journalId', 'a.code as accountCode', 'a.name as accountName', 'l.description', 'l.debit', 'l.credit'])->groupBy('journalId');
        $trialBalance = DB::table('Account as a')->leftJoin('JournalLine as l', 'l.accountId', '=', 'a.id')->leftJoin('JournalEntry as j', function ($join) use ($companyId) {
            $join->on('j.id', '=', 'l.journalId')->where('j.accountBookId', '=', $companyId)->where('j.status', '=', 'POSTED');
        })->where('a.accountBookId', $companyId)->where('a.active', true)->groupBy('a.id', 'a.code', 'a.name', 'a.type')->orderBy('a.code')->get(['a.id', 'a.code', 'a.name', 'a.type', DB::raw('COALESCE(SUM(CASE WHEN j.id IS NOT NULL THEN l.debit ELSE 0 END),0) as debit'), DB::raw('COALESCE(SUM(CASE WHEN j.id IS NOT NULL THEN l.credit ELSE 0 END),0) as credit')]);
        foreach ($journals as $journal) {
            $journal->lines = $lines->get($journal->id, collect())->values();
        }

        return ['accounts' => $accounts, 'branches' => $branches, 'numberSettings' => $numberSettings, 'journals' => $journals, 'fiscalYears' => $fiscalYears, 'trialBalance' => $trialBalance,
            'filters' => ['dateMode' => $dateMode, 'from' => $from, 'to' => $to, 'documentNumber' => $documentNumber, 'sortBy' => $sortBy, 'descending' => $descending]];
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

    public function importJournals(Request $request, GeneralLedgerService $ledger): RedirectResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $data = $request->validate(['file' => ['required', 'file', 'max:2048']]);
        $stream = fopen($data['file']->getRealPath(), 'rb');
        if ($stream === false) {
            throw ValidationException::withMessages(['file' => 'The selected journal file could not be opened.']);
        }

        $headers = fgetcsv($stream, null, ',', '"', '\\');
        if (! is_array($headers)) {
            fclose($stream);
            throw ValidationException::withMessages(['file' => 'The CSV file is empty. Download the journal template and try again.']);
        }
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $expectedHeaders = ['Entry Key', 'Date', 'Description', 'Reference', 'Account Code', 'Debit', 'Credit', 'Line Description'];
        if (array_map(static fn ($header) => mb_strtolower(trim((string) $header)), $headers)
            !== array_map(mb_strtolower(...), $expectedHeaders)) {
            fclose($stream);
            throw ValidationException::withMessages(['file' => 'Use the downloaded journal CSV template with its original column headings.']);
        }

        $accountCodes = DB::table('Account')->where('accountBookId', $companyId)->where('active', true)
            ->get(['id', 'code'])->keyBy(static fn ($account) => mb_strtolower((string) $account->code));
        $entries = [];
        $rowNumber = 1;
        while (($row = fgetcsv($stream, null, ',', '"', '\\')) !== false) {
            $rowNumber++;
            if (count(array_filter($row, static fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }
            if ($rowNumber > 1001 || count($row) !== count($expectedHeaders)) {
                fclose($stream);
                throw ValidationException::withMessages(['file' => 'The CSV must contain no more than 1,000 data rows, with all 8 columns on every row.']);
            }

            [$key, $date, $description, $reference, $accountCode, $debitText, $creditText, $lineDescription] = array_map(static fn ($value) => trim((string) $value), $row);
            $dateParts = explode('-', $date);
            if ($key === '' || $description === '' || count($dateParts) !== 3 || ! checkdate((int) ($dateParts[1] ?? 0), (int) ($dateParts[2] ?? 0), (int) ($dateParts[0] ?? 0)) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                fclose($stream);
                throw ValidationException::withMessages(['file' => "Row {$rowNumber} needs an entry key, a valid YYYY-MM-DD date, and a description."]);
            }
            if (! isset($accountCodes[mb_strtolower($accountCode)])) {
                fclose($stream);
                throw ValidationException::withMessages(['file' => "Row {$rowNumber} uses an unknown or inactive account code: {$accountCode}."]);
            }
            if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $debitText) || ! preg_match('/^\d+(?:\.\d{1,2})?$/', $creditText)) {
                fclose($stream);
                throw ValidationException::withMessages(['file' => "Row {$rowNumber} must contain valid non-negative debit and credit amounts."]);
            }
            $debit = GeneralLedgerService::toCents($debitText);
            $credit = GeneralLedgerService::toCents($creditText);
            if (($debit > 0) === ($credit > 0)) {
                fclose($stream);
                throw ValidationException::withMessages(['file' => "Row {$rowNumber} must have either a debit or a credit amount."]);
            }
            if (! isset($entries[$key])) {
                if (count($entries) >= 100) {
                    fclose($stream);
                    throw ValidationException::withMessages(['file' => 'A single upload can contain at most 100 journal entries.']);
                }
                $entries[$key] = ['date' => $date, 'description' => $description, 'reference' => $reference ?: null, 'lines' => []];
            } elseif ($entries[$key]['date'] !== $date || $entries[$key]['description'] !== $description || $entries[$key]['reference'] !== ($reference ?: null)) {
                fclose($stream);
                throw ValidationException::withMessages(['file' => "Rows for entry {$key} must use the same date, description, and reference."]);
            }
            if (count($entries[$key]['lines']) >= 100) {
                fclose($stream);
                throw ValidationException::withMessages(['file' => "Entry {$key} contains more than 100 lines."]);
            }
            $entries[$key]['lines'][] = ['accountId' => $accountCodes[mb_strtolower($accountCode)]->id, 'debitCents' => $debit, 'creditCents' => $credit, 'description' => $lineDescription ?: null];
        }
        fclose($stream);

        if ($entries === []) {
            throw ValidationException::withMessages(['file' => 'The CSV does not contain any journal lines.']);
        }
        DB::transaction(function () use ($entries, $companyId, $ledger): void {
            foreach ($entries as $entry) {
                $ledger->post($companyId, $entry['date'], $entry['description'], $entry['reference'], $entry['lines']);
            }
        }, 3);

        return back()->with('success', 'Imported '.count($entries).' balanced journal entr'.(count($entries) === 1 ? 'y.' : 'ies.'));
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
