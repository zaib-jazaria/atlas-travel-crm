<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\LegacyAgencyFixture;
use Tests\TestCase;

class TicketingDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-05 00:30:00', 'Asia/Kuala_Lumpur')->utc());
        Schema::create('AccountBook', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('code');
            $table->string('baseCurrency')->default('MYR');
            $table->boolean('active')->default(true);
        });
        Schema::create('User', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('name');
            $table->string('email');
            $table->string('passwordHash');
            $table->string('role');
            $table->boolean('active')->default(true);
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
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('userId')->nullable();
            $table->string('fullName');
            $table->string('employmentStatus');
        });
        Schema::create('TravelEnquiry', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('assignedToUserId');
            $table->string('reference');
            $table->string('customerName');
            $table->string('requestedDestination')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('status');
            $table->dateTime('createdAt');
        });
        Schema::create('TravelBooking', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('salesUserId');
            $table->string('reference');
            $table->string('customerId')->nullable();
            $table->string('packageId')->nullable();
            $table->string('status');
            $table->decimal('total', 18, 2)->default(0);
            $table->integer('travelers')->default(1);
            $table->dateTime('createdAt');
        });
        Schema::create('TravelQuoteRevision', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('bookingId');
            $table->integer('version');
            $table->string('status');
            $table->dateTime('expiresAt');
            $table->dateTime('createdAt');
        });
        foreach (['TravelCustomer', 'TravelPackage'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->string('id')->primary();
                $table->string('accountBookId');
                $table->string('name');
                $table->string('email')->nullable();
                $table->string('phone')->nullable();
                $table->string('destination')->nullable();
            });
        }
        foreach (['2026_10_22_181137_create_roles_and_permissions_tables.php', '2026_10_22_181139_add_role_id_to_user_table.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        DB::table('AccountBook')->insert([
            ['id' => 'company', 'name' => 'Atlas', 'code' => 'ATL'], ['id' => 'other', 'name' => 'Other', 'code' => 'OTH'],
        ]);
        DB::table('User')->insert(['id' => 'staff', 'accountBookId' => 'company', 'name' => 'Amina',
            'email' => 'ticketing@example.test', 'passwordHash' => 'hash', 'role' => 'CLERK']);
        LegacyAgencyFixture::schema();
        $this->seed(RolePermissionSeeder::class);
        LegacyAgencyFixture::memberships();
        LegacyAgencyFixture::memberships();
        $this->actingAs(User::query()->findOrFail('staff'));
    }

    public function test_empty_ticketing_dashboard_has_zero_counts_and_six_months(): void
    {
        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Travel/TicketingDashboard')
            ->where('actions.0.count', 0)->where('actions.1.count', 0)->where('period', 'November 2026')
            ->where('outcomes', ['won' => 0, 'lost' => 0, 'inProgress' => 0])
            ->where('metrics.confirmedThisMonth', 0)->has('bookingTrend', 6)->where('bookingTrend.0.label', 'Jun'));
    }

    public function test_recent_enquiries_use_an_exact_48_hour_window_and_assignment_scope(): void
    {
        $this->enquiry('new', ['createdAt' => now()->subHour()]);
        $this->enquiry('boundary', ['createdAt' => now()->subHours(48)]);
        $this->enquiry('old', ['createdAt' => now()->subHours(48)->subSecond()]);
        $this->enquiry('future', ['createdAt' => now()->addSecond()]);
        $this->enquiry('contacted', ['status' => 'CONTACTED']);
        $this->enquiry('unassigned', ['assignedToUserId' => 'another']);
        $this->enquiry('foreign', ['accountBookId' => 'other']);
        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page->where('actions.0.count', 2));
        $this->getJson('/dashboard/ticketing/records/recent-enquiries')->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.status', 'NEW')->assertJsonPath('data.0.reference', 'EN-new')->assertJsonPath('data.0.href', '/travel/enquiries/new/edit')
            ->assertJsonMissing(['reference' => 'EN-foreign'])->assertJsonMissing(['reference' => 'EN-unassigned']);
    }

    public function test_approval_queue_counts_only_latest_sent_unexpired_undecided_quotes(): void
    {
        foreach (['waiting', 'accepted', 'declined', 'expired', 'ready', 'confirmed', 'cancelled', 'foreign', 'other-staff'] as $id) {
            $this->booking($id, match ($id) {
                'confirmed' => ['status' => 'CONFIRMED'], 'cancelled' => ['status' => 'CANCELLED'],
                'foreign' => ['accountBookId' => 'other'], 'other-staff' => ['salesUserId' => 'another'], default => [],
            });
            $this->quote($id, 1, 'SENT');
        }
        DB::table('TravelCustomer')->insert(['id' => 'customer', 'accountBookId' => 'company', 'name' => 'Amina Customer', 'email' => 'customer@example.test']);
        DB::table('TravelPackage')->insert(['id' => 'package', 'accountBookId' => 'company', 'name' => 'Tokyo Holiday', 'destination' => 'Tokyo']);
        DB::table('TravelBooking')->where('id', 'waiting')->update(['customerId' => 'customer', 'packageId' => 'package']);
        $this->quote('waiting', 2, 'SENT');
        $this->quote('accepted', 2, 'ACCEPTED');
        $this->quote('declined', 2, 'DECLINED');
        DB::table('TravelQuoteRevision')->where('bookingId', 'expired')->update(['expiresAt' => now()]);
        $this->quote('ready', 2, 'LINK_READY');
        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page->where('actions.1.count', 1));
        $this->getJson('/dashboard/ticketing/records/awaiting-approval')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.status', 'QUOTED')->assertJsonPath('data.0.reference', 'AT-waiting')->assertJsonPath('data.0.href', '/travel/bookings/waiting/edit')
            ->assertJsonPath('data.0.customerName', 'Amina Customer')->assertJsonPath('data.0.destination', 'Tokyo');
    }

    public function test_analytics_are_company_and_salesperson_scoped_with_local_month_boundaries(): void
    {
        $this->enquiry('won', ['status' => 'WON']);
        $this->enquiry('lost', ['status' => 'LOST']);
        $this->enquiry('progress', ['status' => 'QUOTED']);
        $this->enquiry('old-won', ['status' => 'WON', 'createdAt' => now()->subMonth()]);
        $this->enquiry('foreign-won', ['status' => 'WON', 'accountBookId' => 'other']);
        $this->booking('local-month', ['status' => 'CONFIRMED', 'total' => 1200, 'travelers' => 2, 'createdAt' => '2026-10-31 16:15:00']);
        $this->booking('previous-month', ['status' => 'CONFIRMED', 'createdAt' => '2026-10-31 15:59:59']);
        $this->booking('quote');
        $this->booking('cancelled', ['status' => 'CANCELLED']);
        $this->booking('other', ['status' => 'CONFIRMED', 'salesUserId' => 'another']);
        $this->booking('foreign', ['status' => 'CONFIRMED', 'accountBookId' => 'other']);
        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('outcomes', ['won' => 1, 'lost' => 1, 'inProgress' => 1])
            ->where('metrics.confirmedThisMonth', 1)->where('metrics.confirmedValue', 1200)
            ->where('metrics.travelersThisMonth', 2)->where('bookingTrend.4.confirmed', 1)
            ->where('bookingTrend.5.confirmed', 1)->where('bookingTrend.5.quoted', 1)->where('bookingTrend.5.cancelled', 1));
    }

    public function test_popup_pagination_does_not_truncate_the_matching_records(): void
    {
        for ($index = 1; $index <= 13; $index++) {
            $this->enquiry('lead-'.$index);
        }
        $first = $this->getJson('/dashboard/ticketing/records/recent-enquiries')->assertOk()->assertJsonCount(10, 'data')
            ->assertJsonPath('total', 13)->assertJsonPath('last_page', 2)->json('data');
        $second = $this->getJson('/dashboard/ticketing/records/recent-enquiries?page=2')->assertOk()->assertJsonCount(3, 'data')->json('data');
        $this->assertCount(13, array_unique(array_column([...$first, ...$second], 'id')));
        $this->getJson('/dashboard/ticketing/records/recent-enquiries?page=0')->assertUnprocessable();
    }

    public function test_popup_permissions_and_role_scope_match_the_dashboard(): void
    {
        $role = Role::query()->where('accountBookId', 'company')->where('name', 'TICKETING')->sole();
        $role->permissions()->sync(Permission::query()->where('accountBookId', 'company')->whereIn('name', ['dashboard.view', 'travel.enquiries.view'])->pluck('id'));
        $this->enquiry('visible');
        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Travel/TicketingDashboard')
            ->where('access.enquiries', true)->where('access.bookings', false)->where('access.createEnquiry', false)
            ->has('actions', 1)->has('bookingTrend', 0));
        $this->getJson('/dashboard/ticketing/records/recent-enquiries')->assertOk()
            ->assertJsonPath('data.0.href', '/modules/travel/enquiries?search=EN-visible');
        $this->getJson('/dashboard/ticketing/records/awaiting-approval')->assertForbidden();
        $this->getJson('/dashboard/ticketing/records/unknown')->assertNotFound();
        DB::table('AtlasCompanyMembership')->where('userId', 'staff')->where('accountBookId', 'company')->update(['role_id' => Role::query()->where('accountBookId', 'company')->where('name', 'ADMIN')->value('id'), 'role' => 'ADMIN']);
        LegacyAgencyFixture::memberships();
        $this->actingAs(User::query()->findOrFail('staff'))->getJson('/dashboard/ticketing/records/recent-enquiries')->assertForbidden();
        $this->app['auth']->guard()->logout();
        $this->getJson('/dashboard/ticketing/records/recent-enquiries')->assertUnauthorized();
    }

    /** @param array<string, mixed> $overrides */
    private function enquiry(string $id, array $overrides = []): void
    {
        DB::table('TravelEnquiry')->insert([...['id' => $id, 'accountBookId' => 'company', 'assignedToUserId' => 'staff',
            'reference' => 'EN-'.$id, 'customerName' => 'Customer '.$id, 'requestedDestination' => 'Tokyo', 'status' => 'NEW', 'createdAt' => now()], ...$overrides]);
    }

    /** @param array<string, mixed> $overrides */
    private function booking(string $id, array $overrides = []): void
    {
        DB::table('TravelBooking')->insert([...['id' => $id, 'accountBookId' => 'company', 'salesUserId' => 'staff',
            'reference' => 'AT-'.$id, 'status' => 'QUOTED', 'total' => 100, 'travelers' => 1, 'createdAt' => now()], ...$overrides]);
    }

    private function quote(string $bookingId, int $version, string $status): void
    {
        DB::table('TravelQuoteRevision')->insert(['id' => $bookingId.'-'.$version, 'bookingId' => $bookingId, 'version' => $version,
            'status' => $status, 'expiresAt' => now()->addDay(), 'createdAt' => now()]);
    }
}
