<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\AccessPermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\LegacyAgencyFixture;
use Tests\TestCase;

class FinanceDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-23 12:00:00', 'Asia/Kuala_Lumpur'));
        Schema::create('AccountBook', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('code');
            $table->string('baseCurrency');
            $table->boolean('active')->default(true);
        });
        Schema::create('User', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('email');
            $table->string('passwordHash');
            $table->string('role');
            $table->string('accountBookId');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        Schema::create('AtlasCompanyMembership', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('userId');
            $table->string('accountBookId');
            $table->string('role');
            $table->boolean('active')->default(true);
        });
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('accountBookId');
            $table->text('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
        });
        Schema::create('Account', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('code');
            $table->string('type');
            $table->string('currency')->default('MYR');
        });
        Schema::create('JournalEntry', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->date('date');
            $table->string('status');
        });
        Schema::create('JournalLine', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('journalId');
            $table->string('accountId');
            $table->decimal('debit', 18, 2);
            $table->decimal('credit', 18, 2);
        });
        foreach (['Customer', 'Supplier'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('accountBookId');
                $table->string('name');
                $table->string('currency');
            });
        }
        foreach (['CustomerInvoice' => 'customerId', 'SupplierInvoice' => 'supplierId'] as $name => $partyKey) {
            Schema::create($name, function (Blueprint $table) use ($partyKey): void {
                $table->string('id')->primary();
                $table->string('accountBookId');
                $table->string($partyKey);
                $table->string('number');
                $table->date('date');
                $table->date('dueDate');
                $table->string('currency')->default('MYR');
                $table->string('status')->default('ISSUED');
                $table->decimal('balance', 18, 2);
            });
        }
        foreach (['CustomerPayment' => 'customerId', 'SupplierPayment' => 'supplierId'] as $name => $partyKey) {
            Schema::create($name, function (Blueprint $table) use ($partyKey): void {
                $table->string('id')->primary();
                $table->string('accountBookId');
                $table->string($partyKey);
                $table->string('number');
                $table->date('date');
                $table->string('status')->default('POSTED');
                $table->string('method')->default('BANK');
                $table->decimal('amount', 18, 2);
            });
        }
        Schema::create('BankAccount', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('glAccountCode');
            $table->string('currency')->default('MYR');
            $table->boolean('active')->default(true);
        });
        (require database_path('migrations/2026_10_22_181137_create_roles_and_permissions_tables.php'))->up();
        (require database_path('migrations/2026_10_22_181139_add_role_id_to_user_table.php'))->up();
        DB::table('AccountBook')->insert([
            ['id' => 'company', 'name' => 'Atlas', 'code' => 'AT', 'baseCurrency' => 'MYR'],
            ['id' => 'other', 'name' => 'Other', 'code' => 'OT', 'baseCurrency' => 'MYR'],
        ]);
        DB::table('User')->insert(['id' => 'admin', 'name' => 'Admin', 'email' => 'dashboard@example.test',
            'passwordHash' => 'hash', 'role' => 'ADMIN', 'accountBookId' => 'company']);
        LegacyAgencyFixture::schema();
        $this->seed(RolePermissionSeeder::class);
        LegacyAgencyFixture::memberships();
        LegacyAgencyFixture::memberships();
        $this->actingAs(User::query()->findOrFail('admin'));
    }

    public function test_empty_finance_overview_has_six_months_and_clear_zero_balances(): void
    {
        $this->get('/modules/finance')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Finance/Overview')
            ->where('month', '2026-10')->where('metrics.profit', '0.00')->where('metrics.revenue.amount', '0.00')
            ->where('metrics.revenue.change', null)->where('cashBalance', null)->where('receivables.count', 0)
            ->has('trend', 6)->has('overdueInvoices', 0)->has('recentReceipts', 0));
    }

    public function test_dashboard_totals_are_exact_company_scoped_and_exclude_drafts_and_voids(): void
    {
        $this->seedActivity();
        $this->get('/modules/finance?month=2026-10')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Finance/Overview')
            ->where('metrics.revenue.amount', '1000.10')->where('metrics.expenses.amount', '250.05')->where('metrics.profit', '750.05')
            ->where('metrics.collections.amount', '400.10')->where('metrics.payments.amount', '100.05')
            ->where('cashBalance', '1550.05')->where('receivables.amount', '750.45')->where('receivables.overdue', '650.25')
            ->where('payables.amount', '250.30')->where('receivables.count', 3)->missing('aging')
            ->has('foreignBalances', 1)->where('foreignBalances.0.currency', 'USD')->where('foreignBalances.0.receivables', '900.00')
            ->has('overdueInvoices', 3)->where('overdueInvoices.0.id', 'foreign')->where('overdueInvoices.1.daysOverdue', 43)
            ->has('recentReceipts', 1)->where('recentReceipts.0.number', 'RCP-1')->where('trend.5.revenue', 100010));
    }

    public function test_month_filter_changes_performance_but_not_current_balances(): void
    {
        $this->seedActivity();
        $this->get('/modules/finance?month=2026-09')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('metrics.revenue.amount', '800.00')->where('metrics.expenses.amount', '0.00')
            ->where('receivables.amount', '750.45')->where('trend.5.key', '2026-09')->has('recentReceipts', 0));
        $this->getJson('/modules/finance?month=2026-13')->assertUnprocessable()->assertJsonValidationErrors('month');
    }

    public function test_only_finance_roles_can_access_the_overview_and_detail_permissions_are_respected(): void
    {
        $this->seedActivity();
        foreach (['TICKETING', 'HR', 'ACCOUNTANT'] as $name) {
            $role = Role::query()->where('accountBookId', 'company')->where('name', $name)->sole();
            DB::table('AtlasCompanyMembership')->where('userId', 'admin')->where('accountBookId', 'company')->update(['role_id' => $role->id, 'role' => AccessPermissions::legacyRole($name)]);
            LegacyAgencyFixture::memberships();
            $this->actingAs(User::query()->findOrFail('admin'));
            $response = $this->get('/modules/finance');
            if ($name === 'ACCOUNTANT') {
                $response->assertOk()->assertInertia(fn (Assert $page) => $page
                    ->where('metrics.revenue.amount', '0.00')->where('receivables.count', 0)
                    ->where('cashBalance', null)->has('recentReceipts', 0));
            } else {
                $response->assertForbidden();
            }
        }
        $restricted = Role::factory()->state(['accountBookId' => 'company'])->create();
        $restricted->permissions()->sync(Permission::query()->where('accountBookId', 'company')->whereIn('name', ['finance.view', 'view-financial-ledger'])->pluck('id'));
        DB::table('AtlasCompanyMembership')->where('userId', 'admin')->where('accountBookId', 'company')->update(['role_id' => $restricted->id]);
        LegacyAgencyFixture::memberships();
        $this->actingAs(User::query()->findOrFail('admin'))->get('/modules/finance')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('links.invoices', null)->where('links.receipts', null)->has('overdueInvoices', 0)->has('recentReceipts', 0));
        $restricted->permissions()->detach(Permission::query()->where('accountBookId', 'company')->where('name', 'view-financial-ledger')->sole());
        $this->get('/modules/finance')->assertForbidden();
    }

    public function test_home_dashboard_sections_follow_the_selected_role_permissions(): void
    {
        $this->createDashboardTables();
        DB::table('AtlasEmployee')->insert(['id' => 'hr-person', 'accountBookId' => 'company', 'userId' => 'admin', 'employmentStatus' => 'ACTIVE']);

        $hrRole = Role::query()->where('accountBookId', 'company')->where('name', 'HR')->sole();
        DB::table('AtlasCompanyMembership')->where('userId', 'admin')->where('accountBookId', 'company')->update(['role_id' => $hrRole->id, 'role' => 'VIEWER']);
        LegacyAgencyFixture::memberships();
        $this->actingAs(User::query()->findOrFail('admin'))->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')->where('access.travel', false)->where('access.bookings', false)
            ->where('access.invoices', false)->where('access.receipts', false)
            ->where('access.employees', true)->where('access.leave', true)
            ->where('people.activeEmployees', 1)->where('metrics.receivables', 0)
            ->has('departures', 0)->where('cashflow', null));

        $ticketingRole = Role::query()->where('accountBookId', 'company')->where('name', 'TICKETING')->sole();
        DB::table('AtlasCompanyMembership')->where('userId', 'admin')->where('accountBookId', 'company')->update(['role_id' => $ticketingRole->id, 'role' => 'CLERK']);
        LegacyAgencyFixture::memberships();
        $this->actingAs(User::query()->findOrFail('admin'))->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Travel/TicketingDashboard')->where('access.enquiries', true)->where('access.bookings', true)
            ->where('actions.0.count', 0)->where('actions.1.count', 0)->has('bookingTrend', 6));
    }

    private function createDashboardTables(): void
    {
        Schema::create('TravelEnquiry', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('assignedToUserId');
            $table->string('status');
            $table->dateTime('createdAt');
        });
        Schema::create('TravelQuoteRevision', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('bookingId');
            $table->integer('version');
            $table->string('status');
            $table->dateTime('expiresAt');
        });
        Schema::create('TravelPackage', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('name');
            $table->string('destination');
            $table->integer('defaultMaxPax')->nullable();
        });
        Schema::create('TravelDeparture', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('packageId');
            $table->date('departureDate')->nullable();
            $table->integer('minimumPax')->default(0);
            $table->integer('maximumPax')->nullable();
            $table->string('status');
        });
        Schema::create('TravelBooking', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('salesUserId')->nullable();
            $table->string('financeInvoiceId')->nullable();
            $table->string('status');
            $table->dateTime('createdAt')->nullable();
            $table->decimal('total', 18, 2)->default(0);
            $table->integer('travelers')->default(0);
            $table->string('departureId')->nullable();
            $table->string('commissionStatus')->nullable();
            $table->decimal('commissionAmount', 18, 2)->default(0);
            $table->text('financeSyncError')->nullable();
        });
        Schema::table('CustomerInvoice', function (Blueprint $table): void {
            $table->decimal('total', 18, 2)->default(0);
            $table->string('einvoiceStatus')->nullable();
        });
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('userId')->nullable();
            $table->string('fullName')->default('HR Person');
            $table->string('employmentStatus');
        });
        Schema::create('AtlasHrAttendance', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('employeeId')->nullable();
            $table->dateTime('clockIn')->nullable();
            $table->dateTime('clockOut')->nullable();
        });
        Schema::create('AtlasHrLeaveRequest', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('employeeId');
            $table->string('status');
            $table->date('startDate');
            $table->date('endDate');
        });
        Schema::create('AtlasHrClaim', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('employeeId');
            $table->string('status');
        });
        Schema::create('TravelReminder', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('status');
            $table->dateTime('dueAt')->nullable();
            $table->string('assigneeId')->nullable();
        });
        Schema::create('TourCostSheet', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('departureId');
        });
    }

    private function seedActivity(): void
    {
        foreach (['company', 'other'] as $company) {
            foreach (['cash' => ['1000', 'ASSET'], 'revenue' => ['4000', 'REVENUE'], 'expense' => ['5000', 'EXPENSE']] as $name => [$code, $type]) {
                DB::table('Account')->insert(['id' => $company.'-'.$name, 'accountBookId' => $company, 'code' => $code, 'type' => $type]);
            }
            foreach (['Customer', 'Supplier'] as $table) {
                DB::table($table)->insert(['id' => $company, 'accountBookId' => $company, 'name' => $company.' party', 'currency' => 'MYR']);
            }
        }
        DB::table('Customer')->insert(['id' => 'usd', 'accountBookId' => 'company', 'name' => 'USD customer', 'currency' => 'USD']);
        $this->journal('prior', 'company', '2026-09-01', 'revenue', '800.00');
        $this->journal('sale', 'company', '2026-10-01', 'revenue', '1000.10');
        $this->journal('cost', 'company', '2026-10-01', 'expense', '250.05');
        $this->journal('draft', 'company', '2026-10-01', 'revenue', '9000.00', 'DRAFT');
        $this->journal('outside', 'other', '2026-10-01', 'revenue', '10000.00');
        DB::table('BankAccount')->insert(['id' => 'bank', 'accountBookId' => 'company', 'glAccountCode' => '1000']);
        foreach ([['old', '2026-09-10', '600.10', 'ISSUED', 'MYR', 'company'], ['today', '2026-10-23', '100.20', 'PARTIAL', 'MYR', 'company'],
            ['recent', '2026-10-22', '50.15', 'ISSUED', 'MYR', 'company'], ['void', '2026-09-01', '5000.00', 'VOID', 'MYR', 'company'],
            ['draft', '2026-09-01', '5000.00', 'DRAFT', 'MYR', 'company'], ['foreign', '2026-09-01', '900.00', 'ISSUED', 'USD', 'company'],
            ['outside', '2026-09-01', '8000.00', 'ISSUED', 'MYR', 'other']] as [$id, $due, $balance, $status, $currency, $company]) {
            DB::table('CustomerInvoice')->insert(['id' => $id, 'accountBookId' => $company, 'customerId' => $currency === 'USD' ? 'usd' : $company,
                'number' => 'INV-'.$id, 'date' => '2026-10-01', 'dueDate' => $due, 'balance' => $balance, 'status' => $status, 'currency' => $currency]);
        }
        DB::table('SupplierInvoice')->insert(['id' => 'bill', 'accountBookId' => 'company', 'supplierId' => 'company',
            'number' => 'BILL-1', 'date' => '2026-10-01', 'dueDate' => '2026-10-22', 'balance' => '250.30']);
        foreach (['company' => '400.10', 'other' => '9000.00', 'usd' => '700.00'] as $party => $amount) {
            DB::table('CustomerPayment')->insert(['id' => $party, 'accountBookId' => $party === 'other' ? 'other' : 'company',
                'customerId' => $party, 'number' => $party === 'company' ? 'RCP-1' : 'RCP-'.$party, 'date' => '2026-10-02', 'amount' => $amount,
                'status' => $party === 'usd' ? 'VOID' : 'POSTED']);
        }
        DB::table('SupplierPayment')->insert(['id' => 'supplier-payment', 'accountBookId' => 'company', 'supplierId' => 'company',
            'number' => 'PAY-1', 'date' => '2026-10-03', 'amount' => '100.05']);
    }

    private function journal(string $id, string $company, string $date, string $type, string $amount, string $status = 'POSTED'): void
    {
        DB::table('JournalEntry')->insert(['id' => $id, 'accountBookId' => $company, 'date' => $date, 'status' => $status]);
        DB::table('JournalLine')->insert([
            ['id' => $id.'-main', 'journalId' => $id, 'accountId' => $company.'-'.$type, 'debit' => $type === 'expense' ? $amount : '0.00', 'credit' => $type === 'revenue' ? $amount : '0.00'],
            ['id' => $id.'-cash', 'journalId' => $id, 'accountId' => $company.'-cash', 'debit' => $type === 'revenue' ? $amount : '0.00', 'credit' => $type === 'expense' ? $amount : '0.00'],
        ]);
    }
}
