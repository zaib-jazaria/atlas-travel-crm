<?php

namespace App\Http\Controllers;

use App\Services\Finance\GeneralLedgerService as Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class FinanceDashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        Gate::authorize('view-financial-ledger');
        $data = $request->validate(['month' => ['sometimes', 'required', 'date_format:Y-m']]);
        $today = now('Asia/Kuala_Lumpur')->startOfDay();
        $month = Carbon::createFromFormat('!Y-m', $data['month'] ?? $today->format('Y-m'), 'Asia/Kuala_Lumpur');
        $company = $request->attributes->get('atlas.company');
        $currency = $company->baseCurrency;
        $permissions = $request->attributes->get('atlas.permissions');
        $can = static fn (string $resource): bool => $permissions === null
            || in_array('finance.'.$resource.'.view', $permissions, true) || in_array('finance.'.$resource.'.manage', $permissions, true);
        $months = [];
        for ($offset = 6; $offset >= 0; $offset--) {
            $date = $month->copy()->subMonths($offset);
            $months[$date->format('Y-m')] = ['key' => $date->format('Y-m'), 'label' => $date->format('M'),
                'revenue' => 0, 'expenses' => 0, 'collections' => 0, 'payments' => 0];
        }
        $from = $month->copy()->subMonths(6)->toDateString();
        $to = $month->copy()->endOfMonth()->toDateString();
        $ledger = $this->ledger($company->id)->whereIn('account.type', ['REVENUE', 'EXPENSE'])
            ->whereBetween('journal.date', [$from, $to])->groupBy('journal.date', 'account.type')
            ->get(['journal.date', 'account.type', DB::raw('SUM(line.debit) as debit'), DB::raw('SUM(line.credit) as credit')]);
        foreach ($ledger as $row) {
            $key = substr($row->date, 0, 7);
            $debit = Money::toCents((string) $row->debit);
            $credit = Money::toCents((string) $row->credit);
            $months[$key][$row->type === 'REVENUE' ? 'revenue' : 'expenses'] += $row->type === 'REVENUE' ? $credit - $debit : $debit - $credit;
        }
        foreach (['collections' => ['CustomerPayment', 'Customer', 'customerId'], 'payments' => ['SupplierPayment', 'Supplier', 'supplierId']] as $key => [$table, $party, $foreignKey]) {
            $rows = DB::table($table.' as payment')->join($party.' as party', 'party.id', '=', 'payment.'.$foreignKey)
                ->where('payment.accountBookId', $company->id)->where('party.accountBookId', $company->id)
                ->where('party.currency', $currency)->where('payment.status', 'POSTED')
                ->whereBetween('payment.date', [$from, $to])->groupBy('payment.date')
                ->get(['payment.date', DB::raw('SUM(payment.amount) as amount')]);
            foreach ($rows as $row) {
                $months[substr($row->date, 0, 7)][$key] += Money::toCents((string) $row->amount);
            }
        }
        $current = $months[$month->format('Y-m')];
        $previous = $months[$month->copy()->subMonth()->format('Y-m')];
        $metrics = [];
        foreach (['revenue', 'expenses', 'collections', 'payments'] as $key) {
            $metrics[$key] = ['amount' => Money::fromCents($current[$key]),
                'change' => $previous[$key] !== 0 ? round(($current[$key] - $previous[$key]) / abs($previous[$key]) * 100, 1) : null];
        }
        $metrics['profit'] = Money::fromCents($current['revenue'] - $current['expenses']);
        $metrics['margin'] = $current['revenue'] > 0 ? round(($current['revenue'] - $current['expenses']) / $current['revenue'] * 100, 1) : null;
        $receivables = $this->balances('CustomerInvoice', $company->id, $today);
        $payables = $this->balances('SupplierInvoice', $company->id, $today);
        $emptyBalance = ['amount' => '0.00', 'overdue' => '0.00', 'count' => 0];
        $aging = [];
        $ranges = [['Not due', null, 0], ['1–30 days', 0, 30], ['31–60 days', 30, 60], ['61–90 days', 60, 90], ['90+ days', 90, null]];
        foreach ($ranges as [$label, $minimum, $maximum]) {
            $query = $this->openInvoices('CustomerInvoice', $company->id, $today)->where('currency', $currency);
            if ($minimum === null) {
                $query->where('dueDate', '>=', $today->toDateString());
            } else {
                $query->where('dueDate', '<', $today->copy()->subDays($minimum)->toDateString());
                if ($maximum !== null) {
                    $query->where('dueDate', '>=', $today->copy()->subDays($maximum)->toDateString());
                }
            }
            $aging[] = ['label' => $label, 'amount' => Money::fromCents(Money::toCents((string) $query->sum('balance')))];
        }
        $overdue = $can('invoices') ? $this->openInvoices('CustomerInvoice', $company->id, $today)
            ->join('Customer as customer', 'customer.id', '=', 'CustomerInvoice.customerId')->where('customer.accountBookId', $company->id)
            ->where('dueDate', '<', $today->toDateString())->orderBy('dueDate')->limit(5)
            ->get(['CustomerInvoice.id', 'number', 'dueDate', 'balance', 'CustomerInvoice.currency', 'customer.name as customer'])
            ->map(fn (object $row): array => [...(array) $row, 'daysOverdue' => (int) Carbon::parse($row->dueDate, 'Asia/Kuala_Lumpur')->startOfDay()->diffInDays($today),
                'href' => route('finance.documents.show', ['kind' => 'invoices', 'id' => $row->id])])->all() : [];
        $receipts = $can('receipts') ? DB::table('CustomerPayment as payment')->join('Customer as customer', 'customer.id', '=', 'payment.customerId')
            ->where('payment.accountBookId', $company->id)->where('customer.accountBookId', $company->id)->where('payment.status', 'POSTED')
            ->whereBetween('payment.date', [$month->toDateString(), $to])->orderByDesc('payment.date')->orderByDesc('payment.id')->limit(5)
            ->get(['payment.id', 'payment.number', 'payment.date', 'payment.amount', 'payment.method', 'customer.name as customer', 'customer.currency'])
            ->map(fn (object $row): array => [...(array) $row, 'href' => route('finance.documents.show', ['kind' => 'receipts', 'id' => $row->id])])->all() : [];
        $bankCodes = DB::table('BankAccount')->where('accountBookId', $company->id)->where('active', true)->where('currency', $currency)->pluck('glAccountCode');
        $cash = $bankCodes->isEmpty() ? null : $this->ledger($company->id)->whereIn('account.code', $bankCodes)
            ->where('account.currency', $currency)->where('journal.date', '<=', $today->toDateString())
            ->selectRaw('COALESCE(SUM(line.debit), 0) as debit, COALESCE(SUM(line.credit), 0) as credit')->first();

        return Inertia::render('Finance/Overview', [
            'month' => $month->format('Y-m'), 'periodLabel' => $month->format('F Y'), 'today' => $today->toDateString(), 'currency' => $currency,
            'metrics' => $metrics, 'trend' => array_values(array_slice($months, 1)),
            'receivables' => $receivables[$currency] ?? $emptyBalance, 'payables' => $payables[$currency] ?? $emptyBalance,
            'foreignBalances' => collect(array_unique([...array_keys($receivables), ...array_keys($payables)]))->reject(fn (string $code): bool => $code === $currency)
                ->map(fn (string $code): array => ['currency' => $code, 'receivables' => $receivables[$code]['amount'] ?? '0.00', 'payables' => $payables[$code]['amount'] ?? '0.00'])->values()->all(),
            'cashBalance' => $cash ? Money::fromCents(Money::toCents((string) $cash->debit) - Money::toCents((string) $cash->credit)) : null,
            'aging' => $aging, 'overdueInvoices' => $overdue, 'recentReceipts' => $receipts,
            'links' => ['invoices' => $can('invoices') ? route('resources.index', ['module' => 'finance', 'resource' => 'invoices']) : null,
                'receipts' => $can('receipts') ? route('resources.index', ['module' => 'finance', 'resource' => 'receipts']) : null,
                'bills' => $can('supplier-bills') ? route('resources.index', ['module' => 'finance', 'resource' => 'supplier-bills']) : null,
                'reports' => $can('reports') ? route('finance.reports', ['from' => $month->toDateString(), 'to' => $to]) : null,
                'banks' => $can('banks') ? route('finance.banks') : null],
        ]);
    }

    private function ledger(string $companyId): Builder
    {
        return DB::table('JournalLine as line')->join('JournalEntry as journal', 'journal.id', '=', 'line.journalId')
            ->join('Account as account', 'account.id', '=', 'line.accountId')->where('journal.accountBookId', $companyId)
            ->where('account.accountBookId', $companyId)->where('journal.status', 'POSTED');
    }

    private function openInvoices(string $table, string $companyId, Carbon $today): Builder
    {
        return DB::table($table)->where($table.'.accountBookId', $companyId)->whereIn('status', ['ISSUED', 'PARTIAL', 'PAID'])
            ->where('balance', '>', 0)->where('date', '<=', $today->toDateString());
    }

    /** @return array<string, array{amount: string, overdue: string, count: int}> */
    private function balances(string $table, string $companyId, Carbon $today): array
    {
        $dueDate = DB::connection()->getQueryGrammar()->wrap('dueDate');

        return $this->openInvoices($table, $companyId, $today)->groupBy('currency')
            ->selectRaw('currency, SUM(balance) as amount, COUNT(*) as count, SUM(CASE WHEN '.$dueDate.' < ? THEN balance ELSE 0 END) as overdue', [$today->toDateString()])
            ->get()->mapWithKeys(fn (object $row): array => [$row->currency => ['amount' => Money::fromCents(Money::toCents((string) $row->amount)),
                'overdue' => Money::fromCents(Money::toCents((string) $row->overdue)), 'count' => (int) $row->count]])->all();
    }
}
