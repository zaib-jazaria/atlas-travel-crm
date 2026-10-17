<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinanceReportsController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $report = (string) $request->query('report', 'profit-loss');
        abort_unless(in_array($report, ['profit-loss', 'balance-sheet', 'trial-balance', 'ar-aging', 'ap-aging', 'general-ledger'], true), 404);
        $from = (string) $request->query('from', now()->startOfYear()->toDateString());
        $to = (string) $request->query('to', now()->toDateString());
        $asOf = (string) $request->query('asOf', $to);
        abort_unless($this->validDate($from) && $this->validDate($to) && $this->validDate($asOf) && $from <= $to, 422, 'Choose a valid date range.');
        [$title, $rows] = $this->buildRows($companyId, $report, $from, $to, $asOf, (string) $request->query('account', ''));

        return Inertia::render('Finance/Reports', ['report' => $report, 'title' => $title, 'rows' => $rows, 'from' => $from, 'to' => $to, 'asOf' => $asOf]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $report = (string) $request->query('report', 'profit-loss');
        abort_unless(in_array($report, ['profit-loss', 'balance-sheet', 'trial-balance', 'ar-aging', 'ap-aging', 'general-ledger'], true), 404);
        $from = (string) $request->query('from', now()->startOfYear()->toDateString());
        $to = (string) $request->query('to', now()->toDateString());
        $asOf = (string) $request->query('asOf', $to);
        abort_unless($this->validDate($from) && $this->validDate($to) && $this->validDate($asOf) && $from <= $to, 422, 'Choose a valid date range.');
        [$title, $rows] = $this->buildRows($companyId, $report, $from, $to, $asOf, (string) $request->query('account', ''));

        return response()->streamDownload(function () use ($rows): void {
            $stream = fopen('php://output', 'w');
            if (! $rows->count()) {
                fputcsv($stream, ['No data']);
                fclose($stream);

                return;
            }
            fputcsv($stream, array_keys((array) $rows->first()));
            foreach ($rows as $row) {
                fputcsv($stream, array_map($this->safeCsvValue(...), array_values((array) $row)));
            } fclose($stream);
        }, str_replace(' ', '-', strtolower($title)).'.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    private function buildRows(string $companyId, string $report, string $from, string $to, string $asOf, string $account): array
    {
        if ($report === 'profit-loss' || $report === 'balance-sheet' || $report === 'trial-balance') {
            $types = match ($report) {
                'profit-loss' => ['REVENUE', 'EXPENSE'], 'balance-sheet' => ['ASSET', 'LIABILITY', 'EQUITY'], default => ['ASSET', 'LIABILITY', 'EQUITY', 'REVENUE', 'EXPENSE']
            };
            $query = DB::table('Account as a')->join('JournalLine as l', 'l.accountId', '=', 'a.id')->join('JournalEntry as j', 'j.id', '=', 'l.journalId')->where('a.accountBookId', $companyId)->where('j.accountBookId', $companyId)->where('j.status', 'POSTED')->whereIn('a.type', $types);
            if ($report === 'profit-loss') {
                $query->whereBetween('j.date', [$from, $to]);
            } else {
                $query->where('j.date', '<=', $asOf);
            }
            $rows = $query->groupBy('a.id', 'a.code', 'a.name', 'a.type')->orderBy('a.code')->get(['a.code', 'a.name', 'a.type', DB::raw('SUM(l.debit) as debit'), DB::raw('SUM(l.credit) as credit')])->map(function ($row) use ($report): object {
                $row->amount = match ([$report, $row->type]) {
                    ['profit-loss', 'REVENUE'], ['balance-sheet', 'LIABILITY'], ['balance-sheet', 'EQUITY'] => (float) $row->credit - (float) $row->debit, default => (float) $row->debit - (float) $row->credit
                };

                return $row;
            });
            $title = match ($report) {
                'profit-loss' => 'Profit and loss', 'balance-sheet' => 'Balance sheet', default => 'Trial balance'
            };

            return [$title, $rows];
        }
        if ($report === 'ar-aging' || $report === 'ap-aging') {
            $isAr = $report === 'ar-aging';
            $table = $isAr ? 'CustomerInvoice' : 'SupplierInvoice';
            $partyTable = $isAr ? 'Customer' : 'Supplier';
            $partyKey = $isAr ? 'customerId' : 'supplierId';
            $rows = DB::table($table.' as i')->join($partyTable.' as p', 'p.id', '=', 'i.'.$partyKey)->where('i.accountBookId', $companyId)->where('p.accountBookId', $companyId)->whereNotIn('i.status', ['VOID', 'CANCELLED'])->where('i.balance', '>', 0)->orderBy('i.dueDate')->get(['i.number', 'i.date', 'i.dueDate', 'i.balance', 'p.code as partyCode', 'p.name as partyName'])->map(function ($row) use ($asOf): object {
                $days = max(0, (int) floor((strtotime($asOf) - strtotime(substr((string) $row->dueDate, 0, 10))) / 86400));
                $row->daysPastDue = $days;
                $row->current = $days === 0 ? (float) $row->balance : 0;
                $row->days1to30 = $days >= 1 && $days <= 30 ? (float) $row->balance : 0;
                $row->days31to60 = $days >= 31 && $days <= 60 ? (float) $row->balance : 0;
                $row->days61to90 = $days >= 61 && $days <= 90 ? (float) $row->balance : 0;
                $row->over90 = $days > 90 ? (float) $row->balance : 0;

                return $row;
            });

            return [$isAr ? 'Accounts receivable aging' : 'Accounts payable aging', $rows];
        }
        $query = DB::table('JournalLine as l')->join('JournalEntry as j', 'j.id', '=', 'l.journalId')->join('Account as a', 'a.id', '=', 'l.accountId')->where('j.accountBookId', $companyId)->where('a.accountBookId', $companyId)->where('j.status', 'POSTED')->whereBetween('j.date', [$from, $to]);
        if ($account !== '') {
            $query->where('a.id', $account);
        }

        return ['General ledger', $query->orderBy('a.code')->orderBy('j.date')->orderBy('j.number')->get(['a.code as accountCode', 'a.name as accountName', 'j.date', 'j.number as journalNumber', 'j.description as journalDescription', 'l.description as lineDescription', 'l.debit', 'l.credit'])];
    }

    private function validDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function safeCsvValue(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        return preg_match('/^[=+@\-\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    private function authorizeFinance(Request $request): void
    {
        abort_unless(in_array($request->attributes->get('atlas.role'), ['OWNER', 'ADMIN', 'ACCOUNTANT'], true), 403);
    }
}
