<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Finance\GeneralLedgerService;
use App\Services\TravelEInvoiceComplianceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FinanceOperationsTest extends TestCase
{
    private const ACCOUNT_CASH = '11111111-1111-4111-8111-111111111111';

    private const ACCOUNT_EQUITY = '22222222-2222-4222-8222-222222222222';

    public function test_finance_decimal_helpers_preserve_currency_cents_and_quantity_scale(): void
    {
        $this->assertSame(417, GeneralLedgerService::quantityPriceToCents('1.2500', '3.3333'));
        $this->assertSame('4.17', GeneralLedgerService::fromCents(417));
        $this->assertSame(-417, GeneralLedgerService::toSignedCents('-4.17'));
        $this->assertSame(123456, GeneralLedgerService::toQuantityUnits('12.3456'));
        $this->assertSame('12.3456', GeneralLedgerService::fromQuantityUnits(123456));
    }

    public function test_air_ticket_einvoice_components_are_split_one_document_per_passenger_ticket(): void
    {
        $service = new TravelEInvoiceComplianceService;
        $documents = $service->documentsForBooking([
            'buyer' => ['name' => 'Travel buyer'],
            'passengers' => [
                ['id' => 'pax-1', 'name' => 'Passenger One'],
                ['id' => 'pax-2', 'name' => 'Passenger Two'],
            ],
            'items' => [
                ['id' => 'ticket-1', 'componentType' => 'FLIGHT', 'passengerId' => 'pax-1'],
                ['id' => 'ticket-2', 'componentType' => 'FLIGHT', 'passengerId' => 'pax-2'],
                ['id' => 'land', 'componentType' => 'LAND', 'passengerId' => 'pax-1'],
            ],
        ]);

        $flightDocuments = array_values(array_filter($documents, fn (array $document): bool => $document['documentKind'] === 'AIR_TICKET'));
        $this->assertCount(2, $flightDocuments);
        $this->assertSame(['ticket-1', 'ticket-2'], array_map(fn (array $document): string => $document['items'][0]['id'], $flightDocuments));
        $this->assertSame('Passenger One', $flightDocuments[0]['buyer']['name']);
    }

    public function test_invoice_creation_routes_resolve_to_the_form_instead_of_a_document_lookup(): void
    {
        $owner = $this->seedFinance();

        Schema::create('TravelPackage', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('name');
        });
        Schema::create('TravelDeparture', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('packageId');
            $table->string('status');
            $table->date('departureDate');
        });
        $this->actingAs($owner)->get('/finance/invoices/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Finance/InvoiceForm')->where('kind', 'invoices'));

        $this->actingAs($owner)->get('/finance/supplier-bills/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Finance/InvoiceForm')->where('kind', 'supplier-bills'));
    }

    public function test_customer_can_be_created_edited_and_archived_without_losing_the_record(): void
    {
        $owner = $this->seedFinance();
        $this->actingAs($owner)->post('/finance/parties/customers', [
            'code' => 'C-100', 'name' => 'Nadia Travel', 'email' => 'NADIA@EXAMPLE.TEST', 'phone' => '60123456789',
            'taxId' => '', 'brn' => '', 'addressLine1' => '', 'addressLine2' => '', 'city' => '', 'state' => '', 'postalCode' => '',
            'country' => 'MY', 'currency' => 'MYR', 'creditLimit' => '5000.00', 'externalReference' => 'CRM-1', 'active' => true,
            'customerType' => 'BUSINESS', 'governmentExempt' => false, 'requiresEinvoice' => false,
        ])->assertRedirect('/finance/parties/customers');

        $customer = DB::table('Customer')->where('code', 'C-100')->first();
        $this->assertSame('nadia travel', strtolower($customer->name));
        $this->actingAs($owner)->put('/finance/parties/customers/'.$customer->id, [
            'code' => 'C-100', 'name' => 'Nadia Holidays', 'email' => '', 'phone' => '', 'taxId' => '', 'brn' => '',
            'addressLine1' => '', 'addressLine2' => '', 'city' => '', 'state' => '', 'postalCode' => '',
            'country' => 'MY', 'currency' => 'MYR', 'creditLimit' => '5000.00', 'externalReference' => 'CRM-1', 'active' => true,
            'customerType' => 'BUSINESS', 'governmentExempt' => false, 'requiresEinvoice' => false,
        ])->assertRedirect('/finance/parties/customers');
        $this->actingAs($owner)->delete('/finance/parties/customers/'.$customer->id)->assertRedirect();
        $this->assertSame('Nadia Holidays', DB::table('Customer')->where('id', $customer->id)->value('name'));
        $this->assertFalse((bool) DB::table('Customer')->where('id', $customer->id)->value('active'));
    }

    public function test_journal_must_balance_and_reversal_keeps_an_audit_entry(): void
    {
        $owner = $this->seedFinance();
        $this->actingAs($owner)->post('/finance/journals', [
            'date' => '2026-10-01', 'description' => 'Opening cash', 'lines' => [
                ['accountId' => self::ACCOUNT_CASH, 'debit' => '100.00', 'credit' => '0.00'],
                ['accountId' => self::ACCOUNT_EQUITY, 'debit' => '0.00', 'credit' => '99.99'],
            ],
        ])->assertSessionHasErrors('lines');
        $this->assertSame(0, DB::table('JournalEntry')->count());

        $this->actingAs($owner)->post('/finance/journals', [
            'date' => '2026-10-01', 'description' => 'Opening cash', 'reference' => 'OPEN-1', 'lines' => [
                ['accountId' => self::ACCOUNT_CASH, 'debit' => '100.00', 'credit' => '0.00'],
                ['accountId' => self::ACCOUNT_EQUITY, 'debit' => '0.00', 'credit' => '100.00'],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $original = DB::table('JournalEntry')->first();
        $this->assertSame('POSTED', $original->status);
        $this->assertEquals(100, $original->totalDebit);

        $this->actingAs($owner)->post('/finance/journals/'.$original->id.'/reverse', [
            'date' => '2026-10-02', 'reason' => 'Correction after review',
        ])->assertSessionHasNoErrors();
        $this->assertSame('REVERSED', DB::table('JournalEntry')->where('id', $original->id)->value('status'));
        $this->assertSame(2, DB::table('JournalEntry')->count());
        $this->assertEquals(100, DB::table('JournalLine')->where('journalId', '!=', $original->id)->sum('credit'));
    }

    public function test_finance_reports_are_company_scoped_and_load(): void
    {
        $owner = $this->seedFinance();
        DB::table('JournalEntry')->insert(['id' => 'journal-own', 'accountBookId' => 'company', 'number' => 'JV-1', 'fiscalYearId' => 'fiscal', 'date' => '2026-10-01', 'description' => '=1+1', 'status' => 'POSTED', 'totalDebit' => 100, 'totalCredit' => 100, 'createdAt' => now(), 'updatedAt' => now()]);
        DB::table('JournalLine')->insert([
            ['id' => 'line-own-1', 'journalId' => 'journal-own', 'accountId' => self::ACCOUNT_CASH, 'debit' => 100, 'credit' => 0],
            ['id' => 'line-own-2', 'journalId' => 'journal-own', 'accountId' => self::ACCOUNT_EQUITY, 'debit' => 0, 'credit' => 100],
        ]);
        $this->actingAs($owner)->get('/finance/reports?report=trial-balance&asOf=2026-10-31')->assertInertia(fn (Assert $page) => $page
            ->component('Finance/Reports')->where('title', 'Trial balance')->where('rows.0.accountName', 'Cash')->where('rows.0.debit', '100.00'));
        $this->actingAs($owner)->get('/finance/accounting')->assertInertia(fn (Assert $page) => $page
            ->component('Finance/Journals')->where('journals.data.0.number', 'JV-1')->where('trialBalance.0.name', 'Cash'));
        $export = $this->actingAs($owner)->get('/finance/reports/export?report=general-ledger&from=2026-01-01&to=2026-12-31');
        $this->assertStringContainsString("'=1+1", $export->streamedContent());
    }

    public function test_customer_and_supplier_report_lists_load_the_expected_reports(): void
    {
        $owner = $this->seedFinance();
        $this->seedPartyReportingData();
        $reportTitles = [
            'customers' => [
                'ar-aging' => 'Customer aging summary', 'customer-ledger' => 'Customer ledger',
                'customer-statement' => 'Customer statement', 'customer-invoices-due' => 'Customer invoices due',
                'customer-invoices-due-installment' => 'Customer invoices due (installment balances)',
                'customer-invoice-detail' => 'Customer invoice listing with detail', 'sales-by-customer' => 'Sales report by customer',
                'sales-by-item' => 'Sales report by item', 'sales-by-salesperson' => 'Sales report by salesperson',
                'collection-by-salesperson' => 'Monthly collection by salesperson', 'commission-by-sales' => 'Commission report by sales',
            ],
            'suppliers' => [
                'supplier-invoices-due' => 'Supplier invoices due', 'ap-aging' => 'Supplier aging summary',
                'supplier-ledger' => 'Supplier ledger', 'supplier-statement' => 'Supplier statement',
                'supplier-invoice-detail' => 'Supplier invoice listing with detail', 'purchases-by-supplier' => 'Purchase report by supplier',
                'purchases-by-item' => 'Purchase report by item', 'purchases-by-salesperson' => 'Purchase report by salesperson',
                'purchase-orders-by-customer' => 'Purchase order report by customer',
            ],
        ];

        foreach ($reportTitles as $scope => $reports) {
            foreach ($reports as $report => $title) {
                $this->actingAs($owner)->get('/finance/reports?scope='.$scope.'&report='.$report.'&from=2026-01-01&to=2026-12-31&asOf=2026-10-31')
                    ->assertOk()->assertInertia(fn (Assert $page) => $page
                    ->component('Finance/Reports')->where('scope', $scope)->where('report', $report)->where('title', $title)
                    ->has('reportOptions.'.$report));
            }
        }
    }

    public function test_customer_reports_reconcile_invoice_receipt_credit_note_and_sales_totals(): void
    {
        $owner = $this->seedFinance();
        $this->seedPartyReportingData();

        $this->actingAs($owner)->get('/finance/reports?scope=customers&report=ar-aging&asOf=2026-10-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.balance', '70.00')->where('totals.balance', '70.00'));
        $this->actingAs($owner)->get('/finance/reports?scope=customers&report=customer-ledger&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->has('rows', 3)->where('rows.2.runningBalance', '70.00'));
        $this->actingAs($owner)->get('/finance/reports?scope=customers&report=sales-by-customer&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.invoiceCount', 1)->where('rows.0.salesAmount', 100));
        $this->actingAs($owner)->get('/finance/reports?scope=customers&report=customer-invoices-due-installment&asOf=2026-10-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.installmentDue', '70.00'));
        $this->actingAs($owner)->get('/finance/reports?scope=customers&report=customer-invoice-detail&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->has('rows', 2)->where('rows.0.itemCode', 'ITEM-1')->where('rows.0.lineTotal', 60));
        $this->actingAs($owner)->get('/finance/reports?scope=customers&report=sales-by-item&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.1.itemName', 'Report item')->where('rows.1.salesAmount', 60));
        $this->actingAs($owner)->get('/finance/reports?scope=customers&report=sales-by-salesperson&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.salesperson', 'Alya Sales')->where('rows.0.salesAmount', 100));
        $this->actingAs($owner)->get('/finance/reports?scope=customers&report=collection-by-salesperson&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.salesperson', 'Alya Sales')->where('rows.0.collectionAmount', 25));
        $this->actingAs($owner)->get('/finance/reports?scope=customers&report=commission-by-sales&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.salesperson', 'Owner')->where('rows.0.commissionAmount', 15));
    }

    public function test_supplier_reports_reconcile_bill_payment_debit_note_and_purchase_order_totals(): void
    {
        $owner = $this->seedFinance();
        $this->seedPartyReportingData();

        $this->actingAs($owner)->get('/finance/reports?scope=suppliers&report=ap-aging&asOf=2026-10-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.balance', '140.00')->where('totals.balance', '140.00'));
        $this->actingAs($owner)->get('/finance/reports?scope=suppliers&report=supplier-ledger&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->has('rows', 3)->where('rows.2.runningBalance', '140.00'));
        $this->actingAs($owner)->get('/finance/reports?scope=suppliers&report=purchases-by-supplier&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.invoiceCount', 1)->where('rows.0.purchaseAmount', 200));
        $this->actingAs($owner)->get('/finance/reports?scope=suppliers&report=supplier-invoices-due&asOf=2026-10-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.balance', '140.00'));
        $this->actingAs($owner)->get('/finance/reports?scope=suppliers&report=supplier-invoice-detail&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->has('rows', 1)->where('rows.0.itemCode', 'ITEM-1')->where('rows.0.lineTotal', 200));
        $this->actingAs($owner)->get('/finance/reports?scope=suppliers&report=purchases-by-item&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.itemName', 'Report item')->where('rows.0.purchaseAmount', 200));
        $this->actingAs($owner)->get('/finance/reports?scope=suppliers&report=purchases-by-salesperson&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.salesperson', 'Not recorded on supplier invoices')->where('rows.0.purchaseAmount', 200));
        $this->actingAs($owner)->get('/finance/reports?scope=suppliers&report=purchase-orders-by-customer&from=2026-01-01&to=2026-12-31')
            ->assertInertia(fn (Assert $page) => $page->where('rows.0.orderCount', 1)->where('rows.0.orderAmount', 300));
    }

    public function test_bank_accounts_are_company_scoped_and_reconciliation_uses_posted_ledger(): void
    {
        $owner = $this->seedFinance();
        $this->actingAs($owner)->post('/finance/banks', [
            'name' => 'Operating', 'bankName' => 'Maybank', 'accountNumber' => '1234', 'glAccountCode' => '1000',
            'currency' => 'MYR', 'openingBalance' => '250.00',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $bank = DB::table('BankAccount')->first();
        $this->assertSame('company', $bank->accountBookId);

        $this->actingAs($owner)->get('/finance/banks/'.$bank->id.'/reconcile')->assertInertia(fn (Assert $page) => $page
            ->component('Finance/BankReconciliation')->where('bank.name', 'Operating')->where('openingBalance', fn ($balance) => (float) $balance === 250.0)->where('glBalance', '250.00'));

        $this->actingAs($owner)->put('/finance/banks/'.$bank->id, [
            'name' => 'Operating MYR', 'bankName' => 'Maybank', 'accountNumber' => '1234', 'glAccountCode' => '1000',
            'currency' => 'MYR', 'openingBalance' => '250.00', 'active' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Operating MYR', DB::table('BankAccount')->where('id', $bank->id)->value('name'));
    }

    public function test_bank_statement_reconciliation_is_saved_matches_exact_posted_activity_and_locks_when_complete(): void
    {
        $owner = $this->seedFinance();
        DB::table('BankAccount')->insert(['id' => 'bank-test', 'accountBookId' => 'company', 'name' => 'Operating', 'bankName' => 'Maybank',
            'accountNumber' => '1234', 'glAccountCode' => '1000', 'currency' => 'MYR', 'openingBalance' => 0,
            'active' => true, 'createdAt' => now(), 'updatedAt' => now()]);
        DB::table('Account')->insert(['id' => 'account-expense', 'accountBookId' => 'company', 'code' => '5000', 'name' => 'Expense',
            'type' => 'EXPENSE', 'currency' => 'MYR', 'active' => true]);
        DB::table('JournalEntry')->insert(['id' => 'journal-bank', 'accountBookId' => 'company', 'number' => 'JV-BANK', 'fiscalYearId' => 'fiscal',
            'date' => '2026-10-16', 'description' => 'Bank deposit', 'status' => 'POSTED', 'totalDebit' => 25, 'totalCredit' => 25,
            'createdAt' => now(), 'updatedAt' => now()]);
        DB::table('JournalLine')->insert([
            ['id' => 'bank-line', 'journalId' => 'journal-bank', 'accountId' => self::ACCOUNT_CASH, 'debit' => 25, 'credit' => 0],
            ['id' => 'expense-line', 'journalId' => 'journal-bank', 'accountId' => 'account-expense', 'debit' => 0, 'credit' => 25],
        ]);
        $this->actingAs($owner)->post('/finance/banks/bank-test/reconciliations', [
            'statementDate' => '2026-10-16', 'statementBalance' => '25.00',
            'statement' => UploadedFile::fake()->createWithContent('statement.csv', "date,description,amount,reference\n2026-10-16,Deposit,25.00,DEP-1\n"),
        ])->assertRedirect('/finance/banks/bank-test/reconcile')->assertSessionHasNoErrors();
        $reconciliation = DB::table('BankReconciliation')->first();
        $statementLine = DB::table('BankStatementLine')->first();
        $this->assertSame('DRAFT', $reconciliation->status);
        $this->actingAs($owner)->put('/finance/bank-reconciliations/'.$reconciliation->id.'/lines/'.$statementLine->id, ['journalLineId' => 'bank-line'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($owner)->post('/finance/bank-reconciliations/'.$reconciliation->id.'/complete')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('COMPLETED', DB::table('BankReconciliation')->where('id', $reconciliation->id)->value('status'));
    }

    public function test_stock_movements_update_quantity_atomically_and_prevent_negative_inventory(): void
    {
        $owner = $this->seedFinance();
        $this->actingAs($owner)->post('/finance/inventory/items', [
            'code' => 'BAG-1', 'name' => 'Travel bag', 'barcode' => '', 'description' => '', 'uom' => 'PCS',
            'cost' => '15.0000', 'price' => '30.0000', 'reorderLevel' => '2.0000', 'classification' => '',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $item = DB::table('Item')->where('code', 'BAG-1')->first();
        $this->assertSame('company', $item->accountBookId);

        $this->actingAs($owner)->post('/finance/inventory/movements', [
            'itemId' => $item->id, 'type' => 'RECEIVE', 'quantity' => '10.0000', 'unitCost' => '15.0000', 'reference' => 'GRN-1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals(10, DB::table('Item')->where('id', $item->id)->value('onHand'));

        $this->actingAs($owner)->post('/finance/inventory/movements', [
            'itemId' => $item->id, 'type' => 'ISSUE', 'quantity' => '-11.0000', 'unitCost' => '15.0000',
        ])->assertStatus(422);
        $this->assertEquals(10, DB::table('Item')->where('id', $item->id)->value('onHand'));
        $this->assertSame(1, DB::table('StockMovement')->count());
    }

    public function test_sales_order_totals_and_tax_are_calculated_server_side(): void
    {
        $owner = $this->seedFinance();
        $customerId = (string) Str::uuid();
        $taxCodeId = (string) Str::uuid();
        DB::table('Customer')->insert([
            'id' => $customerId, 'accountBookId' => 'company', 'code' => 'C-ORD', 'name' => 'Order Customer',
            'country' => 'MY', 'currency' => 'MYR', 'active' => true, 'createdAt' => now(), 'updatedAt' => now(),
        ]);
        DB::table('TaxCode')->insert([
            'id' => $taxCodeId, 'accountBookId' => 'company', 'code' => 'SST6', 'name' => 'SST 6%',
            'rate' => 0.06, 'active' => true,
        ]);

        $this->actingAs($owner)->post('/finance/orders/sales', [
            'customerId' => $customerId, 'date' => '2026-10-16', 'notes' => '', 'lines' => [[
                'description' => 'Tour luggage', 'quantity' => '2.0000', 'unitPrice' => '100.0000',
                'discount' => '10.00', 'taxCodeId' => $taxCodeId,
            ]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $order = DB::table('SalesOrder')->first();
        $line = DB::table('SalesOrderLine')->where('orderId', $order->id)->first();
        $this->assertSame('SO-00001', $order->number);
        $this->assertEquals(190, $order->subtotal);
        $this->assertEquals(11.4, $order->taxTotal);
        $this->assertEquals(201.4, $order->total);
        $this->assertEquals(190, $line->subtotal);
        $this->assertEquals(11.4, $line->taxAmount);
    }

    public function test_credit_note_changes_customer_balance_and_posts_balanced_journal_atomically(): void
    {
        $owner = $this->seedFinance();
        $customerId = (string) Str::uuid();
        DB::table('Customer')->insert(['id' => $customerId, 'accountBookId' => 'company', 'code' => 'C-CN', 'name' => 'Credit Customer',
            'country' => 'MY', 'currency' => 'MYR', 'outstanding' => 250, 'active' => true, 'createdAt' => now(), 'updatedAt' => now()]);
        DB::table('Account')->insert([
            ['id' => 'account-ar', 'accountBookId' => 'company', 'code' => '1200', 'name' => 'Accounts receivable', 'type' => 'ASSET', 'currency' => 'MYR', 'active' => true],
            ['id' => 'account-revenue', 'accountBookId' => 'company', 'code' => '4000', 'name' => 'Revenue', 'type' => 'INCOME', 'currency' => 'MYR', 'active' => true],
            ['id' => 'account-returns', 'accountBookId' => 'company', 'code' => '4100', 'name' => 'Sales returns', 'type' => 'INCOME', 'currency' => 'MYR', 'active' => true],
            ['id' => 'account-tax', 'accountBookId' => 'company', 'code' => '2100', 'name' => 'Tax control', 'type' => 'LIABILITY', 'currency' => 'MYR', 'active' => true],
        ]);

        $this->actingAs($owner)->post('/finance/adjustments/credit-notes', [
            'customerId' => $customerId, 'date' => '2026-10-16', 'currency' => 'MYR', 'reason' => 'Service adjustment',
            'lines' => [['description' => 'Fare adjustment', 'quantity' => '1', 'unitPrice' => '100.00', 'discount' => '0', 'taxCodeId' => null]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $note = DB::table('CreditNote')->first();
        $this->assertSame('CN-00001', $note->number);
        $this->assertEquals(150, DB::table('Customer')->where('id', $customerId)->value('outstanding'));
        $journal = DB::table('JournalEntry')->where('reference', $note->number)->first();
        $this->assertSame('POSTED', $journal->status);
        $this->assertEquals(100, $journal->totalDebit);
        $this->assertEquals(100, $journal->totalCredit);
    }

    public function test_due_recurring_invoice_creates_invoice_posts_gl_and_advances_from_scheduled_date(): void
    {
        $owner = $this->seedFinance();
        $customerId = (string) Str::uuid();
        $templateId = (string) Str::uuid();
        DB::table('Customer')->insert(['id' => $customerId, 'accountBookId' => 'company', 'code' => 'C-RI', 'name' => 'Repeat Customer',
            'country' => 'MY', 'currency' => 'MYR', 'active' => true, 'createdAt' => now(), 'updatedAt' => now()]);
        DB::table('Account')->insert([
            ['id' => 'account-ar', 'accountBookId' => 'company', 'code' => '1200', 'name' => 'Accounts receivable', 'type' => 'ASSET', 'currency' => 'MYR', 'active' => true],
            ['id' => 'account-revenue', 'accountBookId' => 'company', 'code' => '4000', 'name' => 'Revenue', 'type' => 'INCOME', 'currency' => 'MYR', 'active' => true],
        ]);
        DB::table('RecurringInvoice')->insert(['id' => $templateId, 'accountBookId' => 'company', 'customerId' => $customerId, 'name' => 'Monthly support',
            'frequency' => 'MONTHLY', 'startDate' => '2026-10-01', 'endDate' => '2027-01-01', 'nextRunDate' => '2026-10-01',
            'lastRunDate' => null, 'currency' => 'MYR', 'active' => true, 'createdAt' => now(), 'updatedAt' => now()]);
        DB::table('RecurringInvoiceLine')->insert(['id' => 'recurring-line', 'recurringId' => $templateId, 'itemId' => null,
            'description' => 'Monthly support', 'quantity' => 1, 'unitPrice' => 120, 'taxCodeId' => null, 'lineNo' => 1]);

        $this->actingAs($owner)->post('/finance/recurring-invoices/'.$templateId.'/run')->assertRedirect()->assertSessionHasNoErrors();

        $invoice = DB::table('CustomerInvoice')->first();
        $this->assertSame('INV-'.now('Asia/Kuala_Lumpur')->format('Ymd').'-01', $invoice->number);
        $this->assertSame('2026-10-01', $invoice->date);
        $this->assertSame('2026-11-01', DB::table('RecurringInvoice')->where('id', $templateId)->value('nextRunDate'));
        $this->assertSame($invoice->number, DB::table('JournalEntry')->where('reference', $invoice->number)->value('reference'));
        $this->assertEquals(120, DB::table('Customer')->where('id', $customerId)->value('outstanding'));
    }

    private function seedPartyReportingData(): void
    {
        Schema::table('Customer', function (Blueprint $table): void {
            $table->string('salesperson')->nullable();
        });
        Schema::create('SupplierInvoice', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('supplierId');
            $table->string('number');
            $table->date('date');
            $table->date('dueDate');
            $table->decimal('subtotal', 18, 2);
            $table->decimal('taxTotal', 18, 2);
            $table->decimal('total', 18, 2);
            $table->decimal('paid', 18, 2);
            $table->decimal('balance', 18, 2);
            $table->string('currency');
            $table->string('status');
        });
        Schema::create('SupplierInvoiceLine', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('invoiceId');
            $table->string('itemId')->nullable();
            $table->string('description');
            $table->decimal('quantity', 18, 4);
            $table->decimal('unitPrice', 18, 4);
            $table->decimal('subtotal', 18, 2);
            $table->decimal('taxAmount', 18, 2);
            $table->decimal('total', 18, 2);
            $table->integer('lineNo');
        });
        foreach (['CustomerPayment' => 'customerId', 'SupplierPayment' => 'supplierId'] as $tableName => $partyKey) {
            Schema::create($tableName, function (Blueprint $table) use ($partyKey): void {
                $table->string('id')->primary();
                $table->string('accountBookId');
                $table->string($partyKey);
                $table->string('number');
                $table->date('date');
                $table->decimal('amount', 18, 2);
                $table->string('status');
            });
            $applicationTable = $tableName.'Application';
            Schema::create($applicationTable, function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('paymentId');
                $table->string('invoiceId')->nullable();
                $table->decimal('amount', 18, 2);
            });
        }
        Schema::create('DebitNote', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('supplierId');
            $table->string('invoiceId')->nullable();
            $table->string('number');
            $table->date('date');
            $table->decimal('total', 18, 2);
            $table->string('status');
        });
        Schema::create('TravelBooking', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('salesUserId');
            $table->string('status');
            $table->string('commissionStatus');
            $table->decimal('commissionAmount', 18, 2);
            $table->dateTime('createdAt');
        });

        DB::table('Customer')->insert(['id' => 'customer-report', 'accountBookId' => 'company', 'code' => 'C-REPORT', 'name' => 'Report Customer', 'salesperson' => 'Alya Sales', 'country' => 'MY', 'currency' => 'MYR', 'active' => true]);
        DB::table('Supplier')->insert(['id' => 'supplier-report', 'accountBookId' => 'company', 'code' => 'S-REPORT', 'name' => 'Report Supplier', 'country' => 'MY', 'currency' => 'MYR', 'active' => true]);
        DB::table('Item')->insert(['id' => 'item-report', 'accountBookId' => 'company', 'code' => 'ITEM-1', 'name' => 'Report item', 'uom' => 'PCS', 'cost' => 0, 'price' => 0, 'onHand' => 0, 'reorderLevel' => 0, 'active' => true]);
        DB::table('CustomerInvoice')->insert(['id' => 'customer-invoice-report', 'accountBookId' => 'company', 'customerId' => 'customer-report', 'number' => 'INV-REPORT', 'date' => '2026-10-01', 'dueDate' => '2026-10-10', 'exchangeRate' => 1, 'subtotal' => 100, 'taxTotal' => 0, 'total' => 100, 'paid' => 25, 'balance' => 70, 'currency' => 'MYR', 'status' => 'PARTIAL']);
        DB::table('CustomerInvoiceLine')->insert([
            ['id' => 'customer-line-1', 'invoiceId' => 'customer-invoice-report', 'itemId' => 'item-report', 'description' => 'Report item', 'quantity' => 1, 'unitPrice' => 60, 'discount' => 0, 'taxCodeId' => null, 'subtotal' => 60, 'taxAmount' => 0, 'total' => 60, 'lineNo' => 1],
            ['id' => 'customer-line-2', 'invoiceId' => 'customer-invoice-report', 'itemId' => null, 'description' => 'Other service', 'quantity' => 1, 'unitPrice' => 40, 'discount' => 0, 'taxCodeId' => null, 'subtotal' => 40, 'taxAmount' => 0, 'total' => 40, 'lineNo' => 2],
        ]);
        DB::table('CustomerPayment')->insert(['id' => 'customer-payment-report', 'accountBookId' => 'company', 'customerId' => 'customer-report', 'number' => 'RCP-REPORT', 'date' => '2026-10-05', 'amount' => 25, 'status' => 'POSTED']);
        DB::table('CustomerPaymentApplication')->insert(['id' => 'customer-application-report', 'paymentId' => 'customer-payment-report', 'invoiceId' => 'customer-invoice-report', 'amount' => 25]);
        DB::table('CreditNote')->insert(['id' => 'credit-note-report', 'accountBookId' => 'company', 'customerId' => 'customer-report', 'invoiceId' => 'customer-invoice-report', 'number' => 'CN-REPORT', 'date' => '2026-10-06', 'currency' => 'MYR', 'subtotal' => 5, 'taxTotal' => 0, 'total' => 5, 'status' => 'APPLIED']);
        DB::table('SupplierInvoice')->insert(['id' => 'supplier-invoice-report', 'accountBookId' => 'company', 'supplierId' => 'supplier-report', 'number' => 'BILL-REPORT', 'date' => '2026-10-01', 'dueDate' => '2026-10-10', 'subtotal' => 200, 'taxTotal' => 0, 'total' => 200, 'paid' => 50, 'balance' => 140, 'currency' => 'MYR', 'status' => 'PARTIAL']);
        DB::table('SupplierInvoiceLine')->insert(['id' => 'supplier-line-report', 'invoiceId' => 'supplier-invoice-report', 'itemId' => 'item-report', 'description' => 'Report item', 'quantity' => 2, 'unitPrice' => 100, 'subtotal' => 200, 'taxAmount' => 0, 'total' => 200, 'lineNo' => 1]);
        DB::table('SupplierPayment')->insert(['id' => 'supplier-payment-report', 'accountBookId' => 'company', 'supplierId' => 'supplier-report', 'number' => 'PAY-REPORT', 'date' => '2026-10-05', 'amount' => 50, 'status' => 'POSTED']);
        DB::table('SupplierPaymentApplication')->insert(['id' => 'supplier-application-report', 'paymentId' => 'supplier-payment-report', 'invoiceId' => 'supplier-invoice-report', 'amount' => 50]);
        DB::table('DebitNote')->insert(['id' => 'debit-note-report', 'accountBookId' => 'company', 'supplierId' => 'supplier-report', 'invoiceId' => 'supplier-invoice-report', 'number' => 'DN-REPORT', 'date' => '2026-10-06', 'total' => 10, 'status' => 'APPLIED']);
        DB::table('PurchaseOrder')->insert(['id' => 'purchase-order-report', 'accountBookId' => 'company', 'supplierId' => 'supplier-report', 'number' => 'PO-REPORT', 'date' => '2026-10-02', 'subtotal' => 300, 'taxTotal' => 0, 'total' => 300, 'status' => 'OPEN']);
        DB::table('TravelBooking')->insert(['id' => 'travel-booking-report', 'accountBookId' => 'company', 'salesUserId' => 'owner', 'status' => 'CONFIRMED', 'commissionStatus' => 'APPROVED', 'commissionAmount' => 15, 'createdAt' => '2026-10-02 10:00:00']);
    }

    private function seedFinance(): User
    {
        Schema::create('AtlasBranch', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('code');
            $table->string('name');
            $table->boolean('active')->default(true);
        });
        Schema::create('AtlasFinanceDocumentNumber', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('branchId')->nullable();
            $table->string('documentType');
            $table->string('branchKey');
            $table->boolean('editableOnEntry')->default(false);
        });
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->text('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
        });
        Schema::create('AccountBook', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('code');
            $table->string('baseCurrency');
            $table->boolean('active');
        });
        Schema::create('User', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('email');
            $table->string('name');
            $table->string('passwordHash');
            $table->string('role');
            $table->string('accountBookId');
            $table->boolean('active');
        });
        Schema::create('AtlasCompanyMembership', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('userId');
            $table->string('accountBookId');
            $table->string('role');
            $table->boolean('active');
        });
        Schema::create('Customer', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('code');
            $table->string('externalReference')->nullable();
            $table->string('name');
            $table->string('customerType')->default('BUSINESS');
            $table->boolean('governmentExempt')->default(false);
            $table->boolean('requiresEinvoice')->default(false);
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('taxId')->nullable();
            $table->string('brn')->nullable();
            $table->string('addressLine1')->nullable();
            $table->string('addressLine2')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('postalCode')->nullable();
            $table->string('country');
            $table->string('currency');
            $table->decimal('creditLimit', 18, 2)->default(0);
            $table->decimal('outstanding', 18, 2)->default(0);
            $table->boolean('active');
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
            $table->unique(['accountBookId', 'code']);
        });
        Schema::create('CustomerContactPerson', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('customerId');
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('jobTitle')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('Supplier', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('code');
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('taxId')->nullable();
            $table->string('brn')->nullable();
            $table->string('addressLine1')->nullable();
            $table->string('addressLine2')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('postalCode')->nullable();
            $table->string('country');
            $table->string('currency');
            $table->decimal('outstanding', 18, 2)->default(0);
            $table->boolean('active');
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
            $table->unique(['accountBookId', 'code']);
        });
        Schema::create('Account', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('code');
            $table->string('name');
            $table->string('type');
            $table->string('currency');
            $table->string('parentId')->nullable();
            $table->string('taxCodeId')->nullable();
            $table->boolean('active');
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('FiscalYear', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->integer('year');
            $table->date('startDate');
            $table->date('endDate');
            $table->boolean('closed');
        });
        Schema::create('BankAccount', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('name');
            $table->string('bankName')->nullable();
            $table->string('accountNumber')->nullable();
            $table->string('glAccountCode');
            $table->string('currency');
            $table->decimal('openingBalance', 18, 2);
            $table->boolean('active');
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
            $table->unique(['accountBookId', 'name']);
        });
        Schema::create('Item', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('code');
            $table->string('barcode')->nullable();
            $table->string('name');
            $table->string('description')->nullable();
            $table->string('uom');
            $table->decimal('cost', 18, 4);
            $table->decimal('price', 18, 4);
            $table->decimal('onHand', 18, 4);
            $table->decimal('reorderLevel', 18, 4);
            $table->string('classification')->nullable();
            $table->boolean('active');
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
            $table->unique(['accountBookId', 'code']);
        });
        Schema::create('StockMovement', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('itemId');
            $table->string('type');
            $table->decimal('quantity', 18, 4);
            $table->decimal('unitCost', 18, 4);
            $table->string('reference')->nullable();
            $table->string('notes')->nullable();
            $table->dateTime('createdAt')->nullable();
        });
        Schema::create('BankReconciliation', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('bankAccountId');
            $table->date('statementDate');
            $table->decimal('statementBalance', 18, 2);
            $table->string('status');
            $table->string('createdById')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('BankStatementLine', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('reconciliationId');
            $table->date('transactionDate');
            $table->string('description');
            $table->string('reference')->nullable();
            $table->decimal('amount', 18, 2);
            $table->string('matchedJournalLineId')->nullable();
            $table->dateTime('matchedAt')->nullable();
            $table->dateTime('createdAt')->nullable();
        });
        Schema::create('TaxCode', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('code');
            $table->string('name');
            $table->decimal('rate', 7, 4);
            $table->boolean('active');
        });
        Schema::create('SalesOrder', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('customerId');
            $table->string('number');
            $table->date('date');
            $table->decimal('subtotal', 18, 2);
            $table->decimal('taxTotal', 18, 2);
            $table->decimal('total', 18, 2);
            $table->string('status');
            $table->string('notes')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('SalesOrderLine', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('orderId');
            $table->string('itemId')->nullable();
            $table->string('description');
            $table->decimal('quantity', 18, 4);
            $table->decimal('unitPrice', 18, 4);
            $table->decimal('discount', 18, 2);
            $table->string('taxCodeId')->nullable();
            $table->decimal('taxAmount', 18, 2);
            $table->decimal('subtotal', 18, 2);
            $table->decimal('total', 18, 2);
            $table->integer('lineNo');
        });
        Schema::create('PurchaseOrder', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('supplierId');
            $table->string('number');
            $table->date('date');
            $table->decimal('subtotal', 18, 2);
            $table->decimal('taxTotal', 18, 2);
            $table->decimal('total', 18, 2);
            $table->string('status');
            $table->string('notes')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('PurchaseOrderLine', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('orderId');
            $table->string('itemId')->nullable();
            $table->string('description');
            $table->decimal('quantity', 18, 4);
            $table->decimal('unitPrice', 18, 4);
            $table->decimal('discount', 18, 2);
            $table->string('taxCodeId')->nullable();
            $table->decimal('taxAmount', 18, 2);
            $table->decimal('subtotal', 18, 2);
            $table->decimal('total', 18, 2);
            $table->integer('lineNo');
        });
        Schema::create('CreditNote', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('customerId');
            $table->string('invoiceId')->nullable();
            $table->string('number');
            $table->date('date');
            $table->string('reason')->nullable();
            $table->string('currency');
            $table->decimal('subtotal', 18, 2);
            $table->decimal('taxTotal', 18, 2);
            $table->decimal('total', 18, 2);
            $table->string('status');
            $table->string('einvoiceStatus')->nullable();
            $table->string('notes')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('CreditNoteLine', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('creditNoteId');
            $table->string('itemId')->nullable();
            $table->string('description');
            $table->decimal('quantity', 18, 4);
            $table->decimal('unitPrice', 18, 4);
            $table->decimal('discount', 18, 2);
            $table->string('taxCodeId')->nullable();
            $table->decimal('taxAmount', 18, 2);
            $table->decimal('subtotal', 18, 2);
            $table->decimal('total', 18, 2);
            $table->integer('lineNo');
        });
        Schema::create('CustomerInvoice', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('customerId');
            $table->string('number');
            $table->string('externalReference')->nullable();
            $table->date('date');
            $table->date('dueDate');
            $table->string('currency');
            $table->decimal('exchangeRate', 18, 8);
            $table->decimal('subtotal', 18, 2);
            $table->decimal('taxTotal', 18, 2);
            $table->decimal('total', 18, 2);
            $table->decimal('paid', 18, 2);
            $table->decimal('balance', 18, 2);
            $table->string('status');
            $table->string('notes')->nullable();
            $table->string('einvoiceStatus')->nullable();
            $table->string('einvoiceUuid')->nullable();
            $table->string('einvoiceLongId')->nullable();
            $table->string('einvoiceQR')->nullable();
            $table->dateTime('einvoiceValidatedAt')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('CustomerInvoiceLine', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('invoiceId');
            $table->string('itemId')->nullable();
            $table->string('description');
            $table->decimal('quantity', 18, 4);
            $table->decimal('unitPrice', 18, 4);
            $table->decimal('discount', 18, 2);
            $table->string('taxCodeId')->nullable();
            $table->decimal('taxAmount', 18, 2);
            $table->decimal('subtotal', 18, 2);
            $table->decimal('total', 18, 2);
            $table->integer('lineNo');
        });
        Schema::create('RecurringInvoice', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('customerId');
            $table->string('name');
            $table->string('frequency');
            $table->date('startDate');
            $table->date('endDate')->nullable();
            $table->date('nextRunDate');
            $table->date('lastRunDate')->nullable();
            $table->string('currency');
            $table->string('notes')->nullable();
            $table->boolean('active');
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('RecurringInvoiceLine', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('recurringId');
            $table->string('itemId')->nullable();
            $table->string('description');
            $table->decimal('quantity', 18, 4);
            $table->decimal('unitPrice', 18, 4);
            $table->string('taxCodeId')->nullable();
            $table->integer('lineNo');
        });
        Schema::create('JournalEntry', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('number');
            $table->string('fiscalYearId')->nullable();
            $table->date('date');
            $table->string('description');
            $table->string('reference')->nullable();
            $table->string('status');
            $table->decimal('totalDebit', 18, 2);
            $table->decimal('totalCredit', 18, 2);
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('JournalLine', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('journalId');
            $table->string('accountId');
            $table->string('description')->nullable();
            $table->decimal('debit', 18, 2)->default(0);
            $table->decimal('credit', 18, 2)->default(0);
        });
        Schema::create('document_sequence', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('prefix');
            $table->integer('nextValue');
            $table->dateTime('updatedAt')->nullable();
            $table->unique(['accountBookId', 'prefix']);
        });
        DB::table('AccountBook')->insert(['id' => 'company', 'name' => 'Atlas Test', 'code' => 'AT', 'baseCurrency' => 'MYR', 'active' => true]);
        DB::table('User')->insert(['id' => 'owner', 'email' => 'owner@example.test', 'name' => 'Owner', 'passwordHash' => password_hash('test-password', PASSWORD_BCRYPT), 'role' => 'OWNER', 'accountBookId' => 'company', 'active' => true]);
        DB::table('FiscalYear')->insert(['id' => 'fiscal', 'accountBookId' => 'company', 'year' => 2026, 'startDate' => '2026-01-01', 'endDate' => '2026-12-31', 'closed' => false]);
        DB::table('Account')->insert([
            ['id' => self::ACCOUNT_CASH, 'accountBookId' => 'company', 'code' => '1000', 'name' => 'Cash', 'type' => 'ASSET', 'currency' => 'MYR', 'active' => true],
            ['id' => self::ACCOUNT_EQUITY, 'accountBookId' => 'company', 'code' => '3000', 'name' => 'Equity', 'type' => 'EQUITY', 'currency' => 'MYR', 'active' => true],
        ]);

        return User::query()->findOrFail('owner');
    }
}
