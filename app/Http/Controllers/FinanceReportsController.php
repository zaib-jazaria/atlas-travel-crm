<?php

namespace App\Http\Controllers;

use App\Services\Finance\GeneralLedgerService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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
        abort_unless($this->supportsReport($report), 404);
        $scope = (string) $request->query('scope', $this->scopeForReport($report));
        abort_unless(in_array($scope, ['all', 'customers', 'suppliers'], true), 422, 'Choose a valid report group.');
        $reportOptions = $this->reportOptions($scope);
        abort_unless(isset($reportOptions[$report]) || $scope === 'all', 404);
        $from = (string) $request->query('from', now()->startOfYear()->toDateString());
        $to = (string) $request->query('to', now()->toDateString());
        $asOf = (string) $request->query('asOf', $to);
        abort_unless($this->validDate($from) && $this->validDate($to) && $this->validDate($asOf) && $from <= $to, 422, 'Choose a valid date range.');
        $filters = $this->filters($request, $from, $to, $asOf);
        [$title, $rows] = $this->buildRows($companyId, $report, $filters);

        return Inertia::render('Finance/Reports', [
            'report' => $report,
            'scope' => $scope,
            'reportOptions' => $scope === 'all' ? $this->financialReportOptions() : $reportOptions,
            'title' => $title,
            'rows' => $rows,
            'from' => $from,
            'to' => $to,
            'asOf' => $asOf,
            'currency' => (string) ($request->attributes->get('atlas.company')->baseCurrency ?? 'MYR'),
            'filters' => $filters,
            'totals' => $this->reportTotals($report, $rows),
            'companyName' => (string) ($request->attributes->get('atlas.company')->name ?? 'Atlas'),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeFinance($request);
        $companyId = $request->attributes->get('atlas.company')->id;
        $report = (string) $request->query('report', 'profit-loss');
        abort_unless($this->supportsReport($report), 404);
        $scope = (string) $request->query('scope', $this->scopeForReport($report));
        abort_unless(in_array($scope, ['all', 'customers', 'suppliers'], true), 422, 'Choose a valid report group.');
        abort_unless(isset($this->reportOptions($scope)[$report]) || $scope === 'all', 404);
        $from = (string) $request->query('from', now()->startOfYear()->toDateString());
        $to = (string) $request->query('to', now()->toDateString());
        $asOf = (string) $request->query('asOf', $to);
        abort_unless($this->validDate($from) && $this->validDate($to) && $this->validDate($asOf) && $from <= $to, 422, 'Choose a valid date range.');
        $filters = $this->filters($request, $from, $to, $asOf);
        [$title, $rows] = $this->buildRows($companyId, $report, $filters);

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

    public function pdf(Request $request)
    {
        $this->authorizeFinance($request);
        $company = $request->attributes->get('atlas.company');
        $report = (string) $request->query('report', 'profit-loss');
        abort_unless($this->supportsReport($report), 404);
        $scope = (string) $request->query('scope', $this->scopeForReport($report));
        abort_unless(in_array($scope, ['all', 'customers', 'suppliers'], true), 422, 'Choose a valid report group.');
        abort_unless(isset($this->reportOptions($scope)[$report]) || $scope === 'all', 404);
        $from = (string) $request->query('from', now()->startOfYear()->toDateString());
        $to = (string) $request->query('to', now()->toDateString());
        $asOf = (string) $request->query('asOf', $to);
        abort_unless($this->validDate($from) && $this->validDate($to) && $this->validDate($asOf) && $from <= $to, 422, 'Choose a valid date range.');
        $filters = $this->filters($request, $from, $to, $asOf);
        [$title, $rows] = $this->buildRows((string) $company->id, $report, $filters);

        return Pdf::loadView('finance.reports-pdf', [
            'title' => $title,
            'rows' => $rows,
            'filters' => $filters,
            'totals' => $this->reportTotals($report, $rows),
            'currency' => (string) ($company->baseCurrency ?? 'MYR'),
            'companyName' => (string) ($company->name ?? 'Atlas'),
        ])->setPaper('a4', 'landscape')->download(str_replace(' ', '-', strtolower($title)).'.pdf');
    }

    private function reportOptions(string $scope): array
    {
        $general = $this->financialReportOptions();
        $customers = [
            'ar-aging' => 'Customer Aging Summary',
            'customer-ledger' => 'Customer Ledger',
            'customer-statement' => 'Customer Statement',
            'customer-invoices-due' => 'Customer Invoices Due',
            'customer-invoices-due-installment' => 'Customer Invoices Due (Instalment)',
            'customer-invoice-detail' => 'Customer Invoice Listing With Detail',
            'sales-by-customer' => 'Sales Report By Customer',
            'sales-by-item' => 'Sales Report By Item',
            'sales-by-salesperson' => 'Sales Report By Salesperson',
            'collection-by-salesperson' => 'Monthly Collection By Salesperson',
            'commission-by-sales' => 'Commission Report by Sales',
        ];
        $suppliers = [
            'supplier-invoices-due' => 'Supplier Invoices Due',
            'ap-aging' => 'Supplier Aging Summary',
            'supplier-ledger' => 'Supplier Ledger',
            'supplier-statement' => 'Supplier Statement',
            'supplier-invoice-detail' => 'Supplier Invoice Listing With Detail',
            'purchases-by-supplier' => 'Purchase Report by Supplier',
            'purchases-by-item' => 'Purchase Report by Item',
            'purchases-by-salesperson' => 'Purchase Report by Salesperson',
            'purchase-orders-by-customer' => 'Purchase Order Report By Customer',
        ];

        return match ($scope) {
            'customers' => $customers,
            'suppliers' => $suppliers,
            default => [...$general, ...$customers, ...$suppliers],
        };
    }

    private function financialReportOptions(): array
    {
        return [
            'general-ledger-summary' => 'General ledger summary',
            'general-ledger' => 'General ledger listing',
            'trial-balance' => 'Trial balance',
            'profit-loss' => 'Profit & Loss',
            'balance-sheet' => 'Balance sheet',
            'cash-flow' => 'Cash flow statement',
        ];
    }

    private function scopeForReport(string $report): string
    {
        if (in_array($report, array_keys($this->reportOptions('customers')), true)) {
            return 'customers';
        }
        if (in_array($report, array_keys($this->reportOptions('suppliers')), true)) {
            return 'suppliers';
        }

        return 'all';
    }

    private function supportsReport(string $report): bool
    {
        return in_array($report, array_keys($this->reportOptions('all')), true);
    }

    private function buildRows(string $companyId, string $report, array $filters): array
    {
        $from = $filters['from'];
        $to = $filters['to'];
        $asOf = $filters['asOf'];
        if ($report === 'cash-flow') {
            return $this->buildCashFlowRows($companyId, $from, $to);
        }
        if ($report === 'trial-balance') {
            return $this->buildTrialBalanceRows($companyId, $filters);
        }
        if ($report === 'general-ledger-summary') {
            return $this->buildGeneralLedgerSummaryRows($companyId, $filters);
        }
        if ($report === 'profit-loss' || $report === 'balance-sheet') {
            return $this->buildStatementRows($companyId, $report, $filters);
        }
        if ($report === 'ar-aging' || $report === 'ap-aging') {
            return $this->buildAgingRows($companyId, $report, $filters);
        }
        if (str_starts_with($report, 'customer-') || str_starts_with($report, 'sales-') || str_starts_with($report, 'collection-') || str_starts_with($report, 'commission-')) {
            return $this->buildCustomerReportRows($companyId, $report, $filters);
        }
        if (str_starts_with($report, 'supplier-') || str_starts_with($report, 'purchases-') || str_starts_with($report, 'purchase-orders-')) {
            return $this->buildSupplierReportRows($companyId, $report, $filters);
        }
        $query = DB::table('JournalLine as l')->join('JournalEntry as j', 'j.id', '=', 'l.journalId')->join('Account as a', 'a.id', '=', 'l.accountId')->where('j.accountBookId', $companyId)->where('a.accountBookId', $companyId)->where('j.status', 'POSTED')->whereBetween('j.date', [$from, $to]);
        $this->applyAccountRange($query, $filters);

        return ['General ledger listing', $query->orderBy('a.code')->orderBy('j.date')->orderBy('j.number')->get(['a.code as accountCode', 'a.name as accountName', 'j.date', 'j.number as journalNumber', 'j.description as journalDescription', 'l.description as lineDescription', 'l.debit', 'l.credit'])];
    }

    private function buildCustomerReportRows(string $companyId, string $report, array $filters): array
    {
        if (in_array($report, ['customer-ledger', 'customer-statement'], true)) {
            return $this->buildPartyLedgerRows($companyId, 'customer', $report === 'customer-statement', $filters);
        }
        if ($report === 'customer-invoices-due' || $report === 'customer-invoices-due-installment') {
            [, $agedRows] = $this->buildAgingRows($companyId, 'ar-aging', $filters);
            $rows = $agedRows->filter(static fn (object $row): bool => substr((string) $row->dueDate, 0, 10) <= $filters['asOf'])
                ->sortBy([['dueDate', 'asc'], ['partyName', 'asc']])->values()
                ->map(function (object $row) use ($report): object {
                    if ($report === 'customer-invoices-due-installment') {
                        $row->installmentDue = $row->balance;
                    }

                    return $row;
                });

            return [$report === 'customer-invoices-due' ? 'Customer invoices due' : 'Customer invoices due (installment balances)', $rows];
        }
        if ($report === 'customer-invoice-detail') {
            return $this->buildInvoiceDetailRows($companyId, 'customer', $filters);
        }
        if ($report === 'sales-by-customer') {
            $rows = DB::table('CustomerInvoice as i')->join('Customer as c', function ($join): void {
                $join->on('c.id', '=', 'i.customerId')->on('c.accountBookId', '=', 'i.accountBookId');
            })
                ->where('i.accountBookId', $companyId)->where('c.accountBookId', $companyId)->whereIn('i.status', ['ISSUED', 'PARTIAL', 'PAID'])
                ->whereBetween('i.date', [$filters['from'], $filters['to']])->groupBy('c.id', 'c.code', 'c.name')
                ->orderBy('c.name')->get(['c.code as partyCode', 'c.name as partyName', DB::raw('COUNT(i.id) as invoiceCount'), DB::raw('SUM(i.subtotal) as subtotal'), DB::raw('SUM(i.taxTotal) as taxTotal'), DB::raw('SUM(i.total) as salesAmount')]);

            return ['Sales report by customer', $rows];
        }
        if ($report === 'sales-by-item') {
            $rows = DB::table('CustomerInvoiceLine as line')->join('CustomerInvoice as invoice', 'invoice.id', '=', 'line.invoiceId')
                ->join('Customer as customer', function ($join): void {
                    $join->on('customer.id', '=', 'invoice.customerId')->on('customer.accountBookId', '=', 'invoice.accountBookId');
                })->leftJoin('Item as item', function ($join) use ($companyId): void {
                    $join->on('item.id', '=', 'line.itemId')->where('item.accountBookId', '=', $companyId);
                })
                ->where('invoice.accountBookId', $companyId)->where('customer.accountBookId', $companyId)->whereIn('invoice.status', ['ISSUED', 'PARTIAL', 'PAID'])
                ->whereBetween('invoice.date', [$filters['from'], $filters['to']])->groupBy('item.code', 'item.name', 'line.description')
                ->orderBy('item.code')->orderBy('line.description')->get([DB::raw('COALESCE(item.code, \'\') as itemCode'), DB::raw('COALESCE(item.name, line.description) as itemName'), DB::raw('SUM(line.quantity) as quantity'), DB::raw('SUM(line.subtotal) as subtotal'), DB::raw('SUM(line.taxAmount) as taxTotal'), DB::raw('SUM(line.total) as salesAmount')]);

            return ['Sales report by item', $rows];
        }
        if ($report === 'sales-by-salesperson') {
            $rows = DB::table('CustomerInvoice as i')->join('Customer as c', function ($join): void {
                $join->on('c.id', '=', 'i.customerId')->on('c.accountBookId', '=', 'i.accountBookId');
            })
                ->where('i.accountBookId', $companyId)->where('c.accountBookId', $companyId)->whereIn('i.status', ['ISSUED', 'PARTIAL', 'PAID'])
                ->whereBetween('i.date', [$filters['from'], $filters['to']])->groupBy('c.salesperson')
                ->orderBy('c.salesperson')->get([DB::raw("COALESCE(NULLIF(TRIM(c.salesperson), ''), 'Not assigned') as salesperson"), DB::raw('COUNT(i.id) as invoiceCount'), DB::raw('SUM(i.subtotal) as subtotal'), DB::raw('SUM(i.taxTotal) as taxTotal'), DB::raw('SUM(i.total) as salesAmount')]);

            return ['Sales report by salesperson', $rows];
        }
        if ($report === 'collection-by-salesperson') {
            $monthExpression = DB::getDriverName() === 'sqlite' ? "strftime('%Y-%m', payment.date)" : "TO_CHAR(payment.date, 'YYYY-MM')";
            $rows = DB::table('CustomerPayment as payment')->join('Customer as customer', function ($join): void {
                $join->on('customer.id', '=', 'payment.customerId')->on('customer.accountBookId', '=', 'payment.accountBookId');
            })
                ->where('payment.accountBookId', $companyId)->where('customer.accountBookId', $companyId)->where('payment.status', 'POSTED')
                ->whereBetween('payment.date', [$filters['from'], $filters['to']])->groupBy('customer.salesperson')
                ->groupByRaw($monthExpression)->orderByRaw($monthExpression)->orderBy('customer.salesperson')
                ->get([DB::raw($monthExpression.' as month'), DB::raw("COALESCE(NULLIF(TRIM(customer.salesperson), ''), 'Not assigned') as salesperson"), DB::raw('COUNT(payment.id) as receiptCount'), DB::raw('SUM(payment.amount) as collectionAmount')]);

            return ['Monthly collection by salesperson', $rows];
        }
        if ($report === 'commission-by-sales') {
            $rows = DB::table('TravelBooking as booking')->join('User as salesperson', 'salesperson.id', '=', 'booking.salesUserId')
                ->where('booking.accountBookId', $companyId)->where('salesperson.accountBookId', $companyId)
                ->whereDate('booking.createdAt', '>=', $filters['from'])->whereDate('booking.createdAt', '<=', $filters['to'])
                ->where('booking.status', 'CONFIRMED')->groupBy('salesperson.id', 'salesperson.name', 'booking.commissionStatus')
                ->orderBy('salesperson.name')->get(['salesperson.name as salesperson', 'booking.commissionStatus as status', DB::raw('COUNT(booking.id) as bookingCount'), DB::raw('SUM(booking.commissionAmount) as commissionAmount')]);

            return ['Commission report by sales', $rows];
        }

        return ['Customer report', collect()];
    }

    private function buildSupplierReportRows(string $companyId, string $report, array $filters): array
    {
        if (in_array($report, ['supplier-ledger', 'supplier-statement'], true)) {
            return $this->buildPartyLedgerRows($companyId, 'supplier', $report === 'supplier-statement', $filters);
        }
        if ($report === 'supplier-invoices-due') {
            [, $agedRows] = $this->buildAgingRows($companyId, 'ap-aging', $filters);
            $rows = $agedRows->filter(static fn (object $row): bool => substr((string) $row->dueDate, 0, 10) <= $filters['asOf'])
                ->sortBy([['dueDate', 'asc'], ['partyName', 'asc']])->values();

            return ['Supplier invoices due', $rows];
        }
        if ($report === 'supplier-invoice-detail') {
            return $this->buildInvoiceDetailRows($companyId, 'supplier', $filters);
        }
        if ($report === 'purchases-by-supplier') {
            $rows = DB::table('SupplierInvoice as i')->join('Supplier as s', function ($join): void {
                $join->on('s.id', '=', 'i.supplierId')->on('s.accountBookId', '=', 'i.accountBookId');
            })
                ->where('i.accountBookId', $companyId)->where('s.accountBookId', $companyId)->whereIn('i.status', ['ISSUED', 'PARTIAL', 'PAID'])
                ->whereBetween('i.date', [$filters['from'], $filters['to']])->groupBy('s.id', 's.code', 's.name')
                ->orderBy('s.name')->get(['s.code as partyCode', 's.name as partyName', DB::raw('COUNT(i.id) as invoiceCount'), DB::raw('SUM(i.subtotal) as subtotal'), DB::raw('SUM(i.taxTotal) as taxTotal'), DB::raw('SUM(i.total) as purchaseAmount')]);

            return ['Purchase report by supplier', $rows];
        }
        if ($report === 'purchases-by-item') {
            $rows = DB::table('SupplierInvoiceLine as line')->join('SupplierInvoice as invoice', 'invoice.id', '=', 'line.invoiceId')
                ->join('Supplier as supplier', function ($join): void {
                    $join->on('supplier.id', '=', 'invoice.supplierId')->on('supplier.accountBookId', '=', 'invoice.accountBookId');
                })->leftJoin('Item as item', function ($join) use ($companyId): void {
                    $join->on('item.id', '=', 'line.itemId')->where('item.accountBookId', '=', $companyId);
                })
                ->where('invoice.accountBookId', $companyId)->where('supplier.accountBookId', $companyId)->whereIn('invoice.status', ['ISSUED', 'PARTIAL', 'PAID'])
                ->whereBetween('invoice.date', [$filters['from'], $filters['to']])->groupBy('item.code', 'item.name', 'line.description')
                ->orderBy('item.code')->orderBy('line.description')->get([DB::raw('COALESCE(item.code, \'\') as itemCode'), DB::raw('COALESCE(item.name, line.description) as itemName'), DB::raw('SUM(line.quantity) as quantity'), DB::raw('SUM(line.subtotal) as subtotal'), DB::raw('SUM(line.taxAmount) as taxTotal'), DB::raw('SUM(line.total) as purchaseAmount')]);

            return ['Purchase report by item', $rows];
        }
        if ($report === 'purchases-by-salesperson') {
            $totals = DB::table('SupplierInvoice as invoice')->join('Supplier as supplier', function ($join): void {
                $join->on('supplier.id', '=', 'invoice.supplierId')->on('supplier.accountBookId', '=', 'invoice.accountBookId');
            })
                ->where('invoice.accountBookId', $companyId)->where('supplier.accountBookId', $companyId)->whereIn('invoice.status', ['ISSUED', 'PARTIAL', 'PAID'])
                ->whereBetween('invoice.date', [$filters['from'], $filters['to']])
                ->selectRaw('COUNT(invoice.id) as invoiceCount, SUM(invoice.subtotal) as subtotal, SUM(invoice.taxTotal) as taxTotal, SUM(invoice.total) as purchaseAmount')->first();
            $rows = (int) $totals->invoiceCount === 0 ? collect() : collect([(object) [
                'salesperson' => 'Not recorded on supplier invoices', 'invoiceCount' => (int) $totals->invoiceCount,
                'subtotal' => $totals->subtotal, 'taxTotal' => $totals->taxTotal, 'purchaseAmount' => $totals->purchaseAmount,
            ]]);

            return ['Purchase report by salesperson', $rows];
        }
        if ($report === 'purchase-orders-by-customer') {
            $totals = DB::table('PurchaseOrder as po')->join('Supplier as supplier', function ($join): void {
                $join->on('supplier.id', '=', 'po.supplierId')->on('supplier.accountBookId', '=', 'po.accountBookId');
            })
                ->where('po.accountBookId', $companyId)->where('supplier.accountBookId', $companyId)->where('po.status', '!=', 'CANCELLED')
                ->whereBetween('po.date', [$filters['from'], $filters['to']])
                ->selectRaw('COUNT(po.id) as orderCount, SUM(po.total) as orderAmount')->first();
            $rows = (int) $totals->orderCount === 0 ? collect() : collect([(object) [
                'customer' => 'Not linked: purchase orders are supplier-based', 'orderCount' => (int) $totals->orderCount,
                'orderAmount' => $totals->orderAmount,
            ]]);

            return ['Purchase order report by customer', $rows];
        }

        return ['Supplier report', collect()];
    }

    private function buildPartyLedgerRows(string $companyId, string $partyKind, bool $statement, array $filters): array
    {
        $isCustomer = $partyKind === 'customer';
        $invoiceTable = $isCustomer ? 'CustomerInvoice' : 'SupplierInvoice';
        $partyTable = $isCustomer ? 'Customer' : 'Supplier';
        $partyKey = $isCustomer ? 'customerId' : 'supplierId';
        $paymentTable = $isCustomer ? 'CustomerPayment' : 'SupplierPayment';
        $noteTable = $isCustomer ? 'CreditNote' : 'DebitNote';
        $openingBalances = [];
        $openingInvoices = DB::table($invoiceTable.' as invoice')->join($partyTable.' as party', 'party.id', '=', 'invoice.'.$partyKey)->where('party.accountBookId', $companyId)
            ->where('invoice.accountBookId', $companyId)->where('party.accountBookId', $companyId)->whereIn('invoice.status', ['ISSUED', 'PARTIAL', 'PAID'])
            ->where('invoice.date', '<', $filters['from'])->groupBy('party.code', 'party.name')->get(['party.code as partyCode', 'party.name as partyName', DB::raw('SUM(invoice.total) as amount')]);
        $openingPayments = DB::table($paymentTable.' as payment')->join($partyTable.' as party', 'party.id', '=', 'payment.'.$partyKey)->where('party.accountBookId', $companyId)
            ->where('payment.accountBookId', $companyId)->where('party.accountBookId', $companyId)->where('payment.status', 'POSTED')
            ->where('payment.date', '<', $filters['from'])->groupBy('party.code', 'party.name')->get(['party.code as partyCode', 'party.name as partyName', DB::raw('SUM(payment.amount) as amount')]);
        $openingNotes = DB::table($noteTable.' as note')->join($partyTable.' as party', 'party.id', '=', 'note.'.$partyKey)->where('party.accountBookId', $companyId)
            ->where('note.accountBookId', $companyId)->where('party.accountBookId', $companyId)->whereIn('note.status', ['ISSUED', 'APPLIED'])
            ->where('note.date', '<', $filters['from'])->groupBy('party.code', 'party.name')->get(['party.code as partyCode', 'party.name as partyName', DB::raw('SUM(note.total) as amount')]);
        foreach ($openingInvoices as $row) {
            $openingBalances[$row->partyCode] = ['name' => $row->partyName, 'amount' => GeneralLedgerService::toCents((string) $row->amount)];
        }
        foreach ($openingPayments as $row) {
            $openingBalances[$row->partyCode]['name'] = $row->partyName;
            $openingBalances[$row->partyCode]['amount'] = ($openingBalances[$row->partyCode]['amount'] ?? 0)
                - GeneralLedgerService::toCents((string) $row->amount);
        }
        foreach ($openingNotes as $row) {
            $openingBalances[$row->partyCode]['name'] = $row->partyName;
            $openingBalances[$row->partyCode]['amount'] = ($openingBalances[$row->partyCode]['amount'] ?? 0)
                - GeneralLedgerService::toCents((string) $row->amount);
        }
        $openingRows = collect($openingBalances)->filter(static fn (array $entry): bool => $entry['amount'] !== 0)
            ->map(function (array $entry, string $partyCode) use ($filters, $isCustomer): object {
                $amount = GeneralLedgerService::fromCents(abs($entry['amount']));

                return (object) [
                    'partyCode' => $partyCode, 'partyName' => $entry['name'], 'transactionDate' => $filters['from'],
                    'reference' => 'OPENING', 'transactionType' => 'Opening balance',
                    'debit' => ($entry['amount'] > 0) === $isCustomer ? $amount : '0.00',
                    'credit' => ($entry['amount'] > 0) === $isCustomer ? '0.00' : $amount,
                    'sortKey' => 0,
                ];
            })->values();
        $invoiceRows = DB::table($invoiceTable.' as invoice')->join($partyTable.' as party', 'party.id', '=', 'invoice.'.$partyKey)->where('party.accountBookId', $companyId)
            ->where('invoice.accountBookId', $companyId)->where('party.accountBookId', $companyId)->whereIn('invoice.status', ['ISSUED', 'PARTIAL', 'PAID'])
            ->whereBetween('invoice.date', [$filters['from'], $filters['to']])->get([
                'party.code as partyCode', 'party.name as partyName', 'invoice.date as transactionDate',
                'invoice.number as reference', 'invoice.total as amount', DB::raw("'Invoice' as transactionType"),
            ])->map(function (object $row) use ($isCustomer): object {
                $row->debit = $isCustomer ? $row->amount : '0.00';
                $row->credit = $isCustomer ? '0.00' : $row->amount;
                $row->sortKey = 1;
                unset($row->amount);

                return $row;
            });
        $paymentRows = DB::table($paymentTable.' as payment')->join($partyTable.' as party', 'party.id', '=', 'payment.'.$partyKey)->where('party.accountBookId', $companyId)
            ->where('payment.accountBookId', $companyId)->where('party.accountBookId', $companyId)->where('payment.status', 'POSTED')
            ->whereBetween('payment.date', [$filters['from'], $filters['to']])->get([
                'party.code as partyCode', 'party.name as partyName', 'payment.date as transactionDate',
                'payment.number as reference', 'payment.amount as amount', DB::raw($isCustomer ? "'Receipt' as transactionType" : "'Payment' as transactionType"),
            ])->map(function (object $row) use ($isCustomer): object {
                $row->debit = $isCustomer ? '0.00' : $row->amount;
                $row->credit = $isCustomer ? $row->amount : '0.00';
                $row->sortKey = 1;
                unset($row->amount);

                return $row;
            });
        $noteRows = DB::table($noteTable.' as note')->join($partyTable.' as party', 'party.id', '=', 'note.'.$partyKey)->where('party.accountBookId', $companyId)
            ->where('note.accountBookId', $companyId)->where('party.accountBookId', $companyId)
            ->whereIn('note.status', ['ISSUED', 'APPLIED'])->whereBetween('note.date', [$filters['from'], $filters['to']])
            ->get(['party.code as partyCode', 'party.name as partyName', 'note.date as transactionDate', 'note.number as reference', 'note.total as amount',
                DB::raw($isCustomer ? "'Credit note' as transactionType" : "'Debit note' as transactionType")])
            ->map(function (object $row) use ($isCustomer): object {
                $row->debit = $isCustomer ? '0.00' : $row->amount;
                $row->credit = $isCustomer ? $row->amount : '0.00';
                $row->sortKey = 1;
                unset($row->amount);

                return $row;
            });
        $rows = $openingRows->concat($invoiceRows)->concat($paymentRows)->concat($noteRows)
            ->sortBy([['partyName', 'asc'], ['transactionDate', 'asc'], ['sortKey', 'asc'], ['reference', 'asc']])->values();
        $balances = [];
        foreach ($rows as $row) {
            $movement = GeneralLedgerService::toCents((string) $row->debit) - GeneralLedgerService::toCents((string) $row->credit);
            $balance = ($balances[$row->partyCode] ?? 0) + ($isCustomer ? $movement : -$movement);
            $balances[$row->partyCode] = $balance;
            $row->runningBalance = GeneralLedgerService::fromCents($balance);
            unset($row->sortKey);
        }

        return [$isCustomer ? ($statement ? 'Customer statement' : 'Customer ledger') : ($statement ? 'Supplier statement' : 'Supplier ledger'), $rows];
    }

    private function buildInvoiceDetailRows(string $companyId, string $partyKind, array $filters): array
    {
        $isCustomer = $partyKind === 'customer';
        $invoiceTable = $isCustomer ? 'CustomerInvoice' : 'SupplierInvoice';
        $lineTable = $isCustomer ? 'CustomerInvoiceLine' : 'SupplierInvoiceLine';
        $partyTable = $isCustomer ? 'Customer' : 'Supplier';
        $partyKey = $isCustomer ? 'customerId' : 'supplierId';
        $rows = DB::table($invoiceTable.' as invoice')->join($partyTable.' as party', 'party.id', '=', 'invoice.'.$partyKey)->where('party.accountBookId', $companyId)
            ->leftJoin($lineTable.' as line', 'line.invoiceId', '=', 'invoice.id')->leftJoin('Item as item', function ($join) use ($companyId): void {
                $join->on('item.id', '=', 'line.itemId')->where('item.accountBookId', '=', $companyId);
            })
            ->where('invoice.accountBookId', $companyId)->where('party.accountBookId', $companyId)->whereIn('invoice.status', ['ISSUED', 'PARTIAL', 'PAID'])
            ->whereBetween('invoice.date', [$filters['from'], $filters['to']])
            ->orderBy('invoice.date')->orderBy('invoice.number')->orderBy('line.lineNo')
            ->get(['party.code as partyCode', 'party.name as partyName', 'invoice.number as invoiceNumber', 'invoice.date', 'invoice.dueDate', 'invoice.status', 'invoice.currency', 'invoice.subtotal as invoiceSubtotal', 'invoice.taxTotal as invoiceTax', 'invoice.total as invoiceTotal', 'line.lineNo', 'line.description as lineDescription', 'line.quantity', 'line.unitPrice', 'line.taxAmount', 'line.total as lineTotal', 'item.code as itemCode', 'item.name as itemName']);

        return [$isCustomer ? 'Customer invoice listing with detail' : 'Supplier invoice listing with detail', $rows];
    }

    private function buildStatementRows(string $companyId, string $report, array $filters): array
    {
        $types = $report === 'profit-loss' ? ['REVENUE', 'EXPENSE'] : ['ASSET', 'LIABILITY', 'EQUITY'];
        $query = DB::table('Account as a')->join('JournalLine as l', 'l.accountId', '=', 'a.id')
            ->join('JournalEntry as j', 'j.id', '=', 'l.journalId')
            ->where('a.accountBookId', $companyId)->where('j.accountBookId', $companyId)
            ->where('j.status', 'POSTED')->whereIn('a.type', $types);
        if ($report === 'profit-loss') {
            $query->whereBetween('j.date', [$filters['from'], $filters['to']]);
        } else {
            $query->where('j.date', '<=', $filters['asOf']);
        }
        $this->applyAccountRange($query, $filters);
        $rows = $query->groupBy('a.id', 'a.code', 'a.name', 'a.type')->orderBy('a.code')
            ->get(['a.code as accountCode', 'a.name as accountName', 'a.type', DB::raw('SUM(l.debit) as debit'), DB::raw('SUM(l.credit) as credit')])
            ->map(function ($row): object {
                $signed = in_array($row->type, ['REVENUE', 'LIABILITY', 'EQUITY'], true)
                    ? GeneralLedgerService::toCents((string) $row->credit) - GeneralLedgerService::toCents((string) $row->debit)
                    : GeneralLedgerService::toCents((string) $row->debit) - GeneralLedgerService::toCents((string) $row->credit);
                $row->amount = GeneralLedgerService::fromCents($signed);

                return $row;
            });
        if ($filters['suppressZero']) {
            $rows = $rows->filter(static fn (object $row): bool => (float) $row->amount !== 0.0)->values();
        }

        return [$report === 'profit-loss' ? 'Profit & Loss' : 'Balance sheet', $rows];
    }

    private function buildTrialBalanceRows(string $companyId, array $filters): array
    {
        $query = DB::table('Account as a')->join('JournalLine as l', 'l.accountId', '=', 'a.id')
            ->join('JournalEntry as j', 'j.id', '=', 'l.journalId')
            ->where('a.accountBookId', $companyId)->where('j.accountBookId', $companyId)->where('j.status', 'POSTED');
        if ($filters['includePrevious']) {
            $query->where('j.date', '<=', $filters['to']);
        } else {
            $query->whereBetween('j.date', [$filters['from'], $filters['to']]);
        }
        $this->applyAccountRange($query, $filters);
        $rows = $query->groupBy('a.id', 'a.code', 'a.name', 'a.type')->orderBy('a.code')
            ->get(['a.code as accountCode', 'a.name as accountName', 'a.type', DB::raw('SUM(l.debit) as debit'), DB::raw('SUM(l.credit) as credit')])
            ->map(function (object $row): object {
                $debitCents = GeneralLedgerService::toCents((string) $row->debit);
                $creditCents = GeneralLedgerService::toCents((string) $row->credit);
                $balance = $debitCents - $creditCents;
                $row->debit = GeneralLedgerService::fromCents(max(0, $balance));
                $row->credit = GeneralLedgerService::fromCents(max(0, -$balance));
                unset($row->type);

                return $row;
            });
        if ($filters['suppressZero']) {
            $rows = $rows->filter(static fn (object $row): bool => (float) $row->debit !== 0.0 || (float) $row->credit !== 0.0)->values();
        }

        return ['Trial balance', $rows];
    }

    private function buildGeneralLedgerSummaryRows(string $companyId, array $filters): array
    {
        $query = DB::table('Account as a')->leftJoin('JournalLine as l', 'l.accountId', '=', 'a.id')
            ->leftJoin('JournalEntry as j', function ($join) use ($companyId, $filters): void {
                $join->on('j.id', '=', 'l.journalId')->where('j.accountBookId', '=', $companyId)->where('j.status', '=', 'POSTED')
                    ->where('j.date', '<=', $filters['to']);
            })->where('a.accountBookId', $companyId);
        if ($filters['accountFrom'] !== '') {
            $query->where('a.code', '>=', $filters['accountFrom']);
        }
        if ($filters['accountTo'] !== '') {
            $query->where('a.code', '<=', $filters['accountTo']);
        }
        $rows = $query->groupBy('a.id', 'a.code', 'a.name', 'a.type')->orderBy('a.code')->get([
            'a.code as accountCode', 'a.name as accountName', 'a.type',
            DB::raw('COALESCE(SUM(CASE WHEN j.date < '.DB::getPdo()->quote($filters['from']).' THEN l.debit ELSE 0 END), 0) as "openingDebit"'),
            DB::raw('COALESCE(SUM(CASE WHEN j.date < '.DB::getPdo()->quote($filters['from']).' THEN l.credit ELSE 0 END), 0) as "openingCredit"'),
            DB::raw('COALESCE(SUM(CASE WHEN j.date >= '.DB::getPdo()->quote($filters['from']).' AND j.date <= '.DB::getPdo()->quote($filters['to']).' THEN l.debit ELSE 0 END), 0) as "periodDebit"'),
            DB::raw('COALESCE(SUM(CASE WHEN j.date >= '.DB::getPdo()->quote($filters['from']).' AND j.date <= '.DB::getPdo()->quote($filters['to']).' THEN l.credit ELSE 0 END), 0) as "periodCredit"'),
        ])->map(function (object $row): object {
            $openDebit = GeneralLedgerService::toCents((string) $row->openingDebit);
            $openCredit = GeneralLedgerService::toCents((string) $row->openingCredit);
            $periodDebit = GeneralLedgerService::toCents((string) $row->periodDebit);
            $periodCredit = GeneralLedgerService::toCents((string) $row->periodCredit);
            $opening = $openDebit - $openCredit;
            $net = $periodDebit - $periodCredit;
            $row->openingBalance = GeneralLedgerService::fromCents($opening);
            $row->debit = GeneralLedgerService::fromCents($periodDebit);
            $row->credit = GeneralLedgerService::fromCents($periodCredit);
            $row->netChange = GeneralLedgerService::fromCents($net);
            $row->closingBalance = GeneralLedgerService::fromCents($opening + $net);
            unset($row->type, $row->openingDebit, $row->openingCredit, $row->periodDebit, $row->periodCredit);

            return $row;
        });
        if ($filters['suppressZero']) {
            $rows = $rows->filter(static fn (object $row): bool => (float) $row->openingBalance !== 0.0 || (float) $row->debit !== 0.0 || (float) $row->credit !== 0.0)->values();
        }

        return ['General ledger summary', $rows];
    }

    private function buildAgingRows(string $companyId, string $report, array $filters): array
    {
        $isReceivable = $report === 'ar-aging';
        $invoiceTable = $isReceivable ? 'CustomerInvoice' : 'SupplierInvoice';
        $partyTable = $isReceivable ? 'Customer' : 'Supplier';
        $partyKey = $isReceivable ? 'customerId' : 'supplierId';
        $applications = $isReceivable ? 'CustomerPaymentApplication' : 'SupplierPaymentApplication';
        $payments = $isReceivable ? 'CustomerPayment' : 'SupplierPayment';
        $notes = $isReceivable ? 'CreditNote' : 'DebitNote';
        $paymentTotals = DB::table($applications.' as application')->join($payments.' as payment', 'payment.id', '=', 'application.paymentId')
            ->where('payment.accountBookId', $companyId)->where('payment.status', 'POSTED')->where('payment.date', '<=', $filters['asOf'])
            ->groupBy('application.invoiceId')->select('application.invoiceId', DB::raw('SUM(application.amount) as "appliedAmount"'));
        $noteTotals = DB::table($notes)->where('accountBookId', $companyId)->whereNotNull('invoiceId')
            ->whereIn('status', ['ISSUED', 'APPLIED'])->where('date', '<=', $filters['asOf'])
            ->groupBy('invoiceId')->select('invoiceId', DB::raw('SUM(total) as "noteAmount"'));
        $rows = DB::table($invoiceTable.' as i')->join($partyTable.' as p', 'p.id', '=', 'i.'.$partyKey)->where('p.accountBookId', $companyId)
            ->leftJoinSub($paymentTotals, 'paid', static fn ($join) => $join->on('paid.invoiceId', '=', 'i.id'))
            ->leftJoinSub($noteTotals, 'adjustment', static fn ($join) => $join->on('adjustment.invoiceId', '=', 'i.id'))
            ->where('i.accountBookId', $companyId)->where('p.accountBookId', $companyId)
            ->whereIn('i.status', ['ISSUED', 'PARTIAL', 'PAID'])->where('i.date', '<=', $filters['asOf'])
            ->orderBy('i.dueDate')->get([
                'i.number', 'i.date', 'i.dueDate', 'i.total', 'p.code as partyCode', 'p.name as partyName',
                DB::raw('COALESCE(paid."appliedAmount", 0) as "paidAmount"'), DB::raw('COALESCE(adjustment."noteAmount", 0) as "noteAmount"'),
            ])->map(function (object $row) use ($filters): ?object {
                $balanceCents = GeneralLedgerService::toCents((string) $row->total)
                    - GeneralLedgerService::toCents((string) $row->paidAmount)
                    - GeneralLedgerService::toCents((string) $row->noteAmount);
                if ($balanceCents <= 0) {
                    return null;
                }
                $dueDate = substr((string) $row->dueDate, 0, 10);
                $days = max(0, (int) floor((strtotime($filters['asOf']) - strtotime($dueDate)) / 86400));
                $row->daysPastDue = $days;
                $row->balance = GeneralLedgerService::fromCents($balanceCents);
                $row->current = GeneralLedgerService::fromCents(0);
                for ($i = 1; $i <= $filters['timeBrackets']; $i++) {
                    $row->{'days'.(($i - 1) * $filters['groupDays'] + 1).'to'.($i * $filters['groupDays'])} = GeneralLedgerService::fromCents(0);
                }
                $overKey = 'over'.($filters['timeBrackets'] * $filters['groupDays']);
                $row->{$overKey} = GeneralLedgerService::fromCents(0);
                if ($days === 0) {
                    $row->current = $row->balance;
                } else {
                    $bucket = (int) ceil($days / $filters['groupDays']);
                    $key = $bucket > $filters['timeBrackets'] ? $overKey : 'days'.(($bucket - 1) * $filters['groupDays'] + 1).'to'.($bucket * $filters['groupDays']);
                    $row->{$key} = $row->balance;
                }
                unset($row->total, $row->paidAmount, $row->noteAmount);

                return $row;
            })->filter()->values();
        if ($filters['suppressZero']) {
            $rows = $rows->filter(static fn (object $row): bool => (float) $row->balance !== 0.0)->values();
        }

        return [$isReceivable ? 'Customer aging summary' : 'Supplier aging summary', $rows];
    }

    private function applyAccountRange($query, array $filters): void
    {
        if ($filters['accountFrom'] !== '') {
            $query->where('a.code', '>=', $filters['accountFrom']);
        }
        if ($filters['accountTo'] !== '') {
            $query->where('a.code', '<=', $filters['accountTo']);
        }
    }

    private function filters(Request $request, string $from, string $to, string $asOf): array
    {
        $groupDays = (int) $request->query('groupDays', 30);
        $timeBrackets = (int) $request->query('timeBrackets', 6);
        abort_unless(in_array($groupDays, [30, 60, 90], true) && $timeBrackets >= 1 && $timeBrackets <= 12, 422, 'Choose a valid aging interval.');

        return [
            'from' => $from, 'to' => $to, 'asOf' => $asOf,
            'suppressZero' => $request->boolean('suppressZero', true),
            'includePrevious' => $request->boolean('includePrevious'),
            'accountFrom' => trim((string) $request->query('accountFrom', '')),
            'accountTo' => trim((string) $request->query('accountTo', '')),
            'groupDays' => $groupDays, 'timeBrackets' => $timeBrackets,
        ];
    }

    private function reportTotals(string $report, $rows): array
    {
        if ($report === 'cash-flow') {
            return [];
        }
        $totals = [];
        foreach (['amount', 'debit', 'credit', 'openingBalance', 'netChange', 'closingBalance', 'current', 'balance', 'subtotal', 'taxTotal', 'salesAmount', 'purchaseAmount', 'collectionAmount', 'commissionAmount', 'installmentDue', 'lineTotal', 'orderAmount'] as $key) {
            if ($rows->isNotEmpty() && isset($rows->first()->{$key})) {
                $cents = $rows->sum(static fn (object $row): int => GeneralLedgerService::toCents((string) ($row->{$key} ?? '0')));
                $totals[$key] = GeneralLedgerService::fromCents($cents);
            }
        }
        foreach ($rows->isNotEmpty() ? array_keys((array) $rows->first()) : [] as $key) {
            if (str_starts_with((string) $key, 'days') || str_starts_with((string) $key, 'over')) {
                $totals[$key] = GeneralLedgerService::fromCents($rows->sum(static fn (object $row): int => GeneralLedgerService::toCents((string) ($row->{$key} ?? '0'))));
            }
        }
        foreach (['invoiceCount', 'receiptCount', 'bookingCount', 'orderCount'] as $key) {
            if ($rows->isNotEmpty() && isset($rows->first()->{$key})) {
                $totals[$key] = (string) $rows->sum(static fn (object $row): int => (int) ($row->{$key} ?? 0));
            }
        }
        if ($rows->isNotEmpty() && isset($rows->first()->quantity)) {
            $totals['quantity'] = GeneralLedgerService::fromQuantityUnits($rows->sum(static fn (object $row): int => GeneralLedgerService::toQuantityUnits((string) ($row->quantity ?? '0'))));
        }

        return $totals;
    }

    /** @return array{0: string, 1: Collection<int, object>} */
    private function buildCashFlowRows(string $companyId, string $from, string $to): array
    {
        $cashCodes = DB::table('BankAccount')->where('accountBookId', $companyId)->where('active', true)
            ->pluck('glAccountCode')->unique()->values();
        $cashAccounts = $cashCodes->isEmpty()
            ? collect()
            : DB::table('Account')->where('accountBookId', $companyId)->whereIn('code', $cashCodes)->where('active', true)->get(['id']);
        $cashAccountIds = $cashAccounts->pluck('id')->all();

        if ($cashAccountIds === []) {
            return ['Cash flow statement', collect([(object) [
                'section' => 'Setup required',
                'amount' => null,
                'note' => 'Add an active bank account linked to a chart-of-accounts entry to report cash movement.',
            ]])];
        }

        $journalIds = DB::table('JournalLine as cashLine')
            ->join('JournalEntry as cashJournal', 'cashJournal.id', '=', 'cashLine.journalId')
            ->where('cashJournal.accountBookId', $companyId)->where('cashJournal.status', 'POSTED')
            ->whereIn('cashLine.accountId', $cashAccountIds)
            ->whereBetween('cashJournal.date', [$from, $to])
            ->distinct()->pluck('cashJournal.id');

        $flows = ['Operating activities' => 0, 'Investing activities' => 0, 'Financing activities' => 0];
        if ($journalIds->isNotEmpty()) {
            $counterLines = DB::table('JournalLine as line')
                ->join('JournalEntry as journal', 'journal.id', '=', 'line.journalId')
                ->join('Account as account', 'account.id', '=', 'line.accountId')
                ->where('journal.accountBookId', $companyId)->where('account.accountBookId', $companyId)
                ->where('journal.status', 'POSTED')->whereIn('journal.id', $journalIds)
                ->whereNotIn('line.accountId', $cashAccountIds)
                ->groupBy('journal.id', 'account.type')->get([
                    'account.type',
                    DB::raw('SUM(line.debit) as debit'),
                    DB::raw('SUM(line.credit) as credit'),
                ]);

            foreach ($counterLines as $line) {
                $debit = GeneralLedgerService::toCents((string) $line->debit);
                $credit = GeneralLedgerService::toCents((string) $line->credit);
                $category = match ($line->type) {
                    'ASSET' => 'Investing activities',
                    'EQUITY' => 'Financing activities',
                    default => 'Operating activities',
                };
                $flows[$category] += $credit - $debit;
            }
        }

        $openingDate = date('Y-m-d', strtotime($from.' -1 day'));
        $openingCents = $this->cashBalanceCents($companyId, $cashAccountIds, '<=', $openingDate);
        $closingCents = $this->cashBalanceCents($companyId, $cashAccountIds, '<=', $to);
        $classifiedMovement = array_sum($flows);
        $actualMovement = $closingCents - $openingCents;
        $unclassifiedMovement = $actualMovement - $classifiedMovement;
        $rows = [
            ['section' => 'Cash and cash equivalents at beginning', 'amount' => GeneralLedgerService::fromCents($openingCents)],
            ['section' => 'Operating activities', 'amount' => GeneralLedgerService::fromCents($flows['Operating activities'])],
            ['section' => 'Investing activities', 'amount' => GeneralLedgerService::fromCents($flows['Investing activities'])],
            ['section' => 'Financing activities', 'amount' => GeneralLedgerService::fromCents($flows['Financing activities'])],
        ];
        if ($unclassifiedMovement !== 0) {
            $rows[] = ['section' => 'Other cash movement', 'amount' => GeneralLedgerService::fromCents($unclassifiedMovement)];
        }
        $rows[] = ['section' => 'Net increase / (decrease) in cash', 'amount' => GeneralLedgerService::fromCents($actualMovement)];
        $rows[] = ['section' => 'Cash and cash equivalents at end', 'amount' => GeneralLedgerService::fromCents($closingCents)];

        return ['Cash flow statement', collect($rows)->map(static fn (array $row): object => (object) $row)];
    }

    /** @param list<string> $accountIds */
    private function cashBalanceCents(string $companyId, array $accountIds, string $operator, string $date): int
    {
        $totals = DB::table('JournalLine as line')
            ->join('JournalEntry as journal', 'journal.id', '=', 'line.journalId')
            ->where('journal.accountBookId', $companyId)->where('journal.status', 'POSTED')
            ->whereIn('line.accountId', $accountIds)->where('journal.date', $operator, $date)
            ->selectRaw('COALESCE(SUM(line.debit), 0) as debit, COALESCE(SUM(line.credit), 0) as credit')->first();

        return GeneralLedgerService::toCents((string) $totals->debit)
            - GeneralLedgerService::toCents((string) $totals->credit);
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
