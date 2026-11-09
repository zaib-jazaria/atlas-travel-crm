<?php

namespace Tests\Feature;

use App\Mail\UserAccessRequested;
use App\Models\Role;
use App\Models\User;
use App\Support\AccessPermissions;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;
use Tests\TwoAgencyFixture;

class PlatformAgencyManagementTest extends TestCase
{
    private TwoAgencyFixture $agencies;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agencies = TwoAgencyFixture::create(true, true);
        Schema::create('platform_agency_audits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('account_book_id')->references('id')->on('AccountBook')->restrictOnDelete();
            $table->text('actor_user_id')->references('id')->on('User')->restrictOnDelete();
            $table->string('action', 32);
            $table->json('changes');
            $table->timestamp('created_at');
        });
        $this->operator = User::forceCreate([
            'id' => (string) Str::uuid(), 'name' => 'Platform Operator', 'email' => 'operator@example.test',
            'passwordHash' => Hash::make(Str::random(64)), 'role' => 'VIEWER', 'accountBookId' => null,
            'active' => true, 'is_platform_owner' => true,
        ]);
        Mail::fake();
    }

    private function form(string $code = 'north-travel'): array
    {
        return ['name' => 'North Travel', 'code' => $code, 'admin_name' => 'North Administrator',
            'admin_email' => $this->agencies->user('user-a')->email];
    }

    public function test_dashboard_lists_agencies_and_counts_each_status(): void
    {
        $this->actingAs($this->operator, 'platform')->get('/platform')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Platform/Index')
                ->where('counts.total', 3)->where('counts.active', 2)->where('counts.suspended', 1)
                ->has('recent', 3)->has('agencies.data', 3)->missing('operator.passwordHash'));
    }

    public function test_creation_provisions_an_independent_admin_and_the_invitation_activates_the_membership(): void
    {
        $existing = $this->existingAgencyCatalogue();
        $response = $this->actingAs($this->operator, 'platform')->post('/platform/agencies', [
            ...$this->form(), 'is_platform_owner' => true, 'active' => false,
        ])->assertSessionHasNoErrors();
        $agency = DB::table('AccountBook')->where('code', 'NORTH-TRAVEL')->sole();
        $url = '/platform/agencies/'.$agency->id;
        $response->assertRedirect($url);
        $admin = User::query()->where('accountBookId', $agency->id)->sole();
        $this->assertSame($this->agencies->user('user-a')->email, $admin->email);
        $this->assertNotSame($this->agencies->id('user-a'), $admin->id);
        $this->assertFalse($admin->is_platform_owner);
        $this->assertFalse($admin->active);
        $this->assertDatabaseHas('AccountBook', ['id' => $agency->id, 'active' => true]);
        $role = Role::query()->where('accountBookId', $agency->id)->sole();
        $this->assertSame('ADMIN', $role->name);
        $catalogue = AccessPermissions::all();
        $permissions = DB::table('permissions')->where('accountBookId', $agency->id);
        $this->assertEquals($catalogue, (clone $permissions)->pluck('display_name', 'name')->all());
        $this->assertEqualsCanonicalizing(array_keys($catalogue), $role->permissions()->pluck('permissions.name')->all());
        $this->assertEqualsCanonicalizing($permissions->pluck('id')->all(), DB::table('permission_role')
            ->where('accountBookId', $agency->id)->where('role_id', $role->id)->pluck('permission_id')->all());
        $this->assertSame(count($catalogue), DB::table('permission_role')->where('accountBookId', $agency->id)->count());
        $this->assertSame(1, DB::table('AtlasCompanyMembership')->where('accountBookId', $agency->id)->count());
        $this->assertEquals($existing, $this->existingAgencyCatalogue());
        $this->assertDatabaseHas('AtlasCompanyMembership', ['userId' => $admin->id, 'accountBookId' => $agency->id, 'role_id' => $role->id, 'active' => false]);
        $this->assertDatabaseHas('platform_agency_audits', ['account_book_id' => $agency->id, 'actor_user_id' => $this->operator->id, 'action' => 'created']);
        $this->assertDatabaseHas('platform_agency_audits', ['account_book_id' => $agency->id, 'actor_user_id' => $this->operator->id, 'action' => 'invitation_created']);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Platform/Agency')
            ->where('userCount', 1)->where('administrators.0.email', $admin->email)->where('administrators.0.invitationStatus', 'Pending')
            ->missing('administrators.0.passwordHash')->missing('administrators.0.password'));
        $mail = Mail::sent(UserAccessRequested::class)->sole();
        $this->assertSame('NORTH-TRAVEL', $mail->agencyCode);
        $this->post('/account/setup/'.basename($mail->setupUrl), [
            'password' => 'NewAgencyPassword123!', 'password_confirmation' => 'NewAgencyPassword123!',
        ])->assertRedirect('/login');
        $this->assertTrue($admin->fresh()->active);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('administrators.0.invitationStatus', 'Accepted'));
        $this->post($url.'/administrators/'.$admin->id.'/invitation/resend')->assertSessionHasErrors('invitation');
        Mail::assertSentCount(1);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['userId' => $admin->id, 'role_id' => $role->id, 'active' => true]);
        $this->post('/login', ['agency_code' => $agency->code, 'email' => $admin->email, 'password' => 'NewAgencyPassword123!'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin, 'web');
    }

    private function existingAgencyCatalogue(): array
    {
        $id = $this->agencies->id('agency-a');

        return [
            DB::table('roles')->where('accountBookId', $id)->orderBy('id')->get()->all(),
            DB::table('permissions')->where('accountBookId', $id)->orderBy('id')->get()->all(),
            DB::table('permission_role')->where('accountBookId', $id)->orderBy('role_id')->orderBy('permission_id')->get()->all(),
            DB::table('User')->where('accountBookId', $id)->orderBy('id')->get()->all(),
        ];
    }

    public function test_initial_admin_can_build_an_agency_catalogue_and_invite_users_with_local_roles(): void
    {
        [, $admin, $token] = $this->pendingAdministrator();
        $id = $admin->accountBookId;
        $this->post('/account/setup/'.$token, [
            'password' => 'NewAgencyPassword123!', 'password_confirmation' => 'NewAgencyPassword123!',
        ])->assertRedirect('/login');
        $this->actingAs($admin->fresh(), 'web')->withSession(['atlas_account_book_id' => $id]);
        foreach (['users', 'roles', 'permissions'] as $section) {
            $this->get('/users/'.$section)->assertOk();
            $this->get('/users/'.$section.'/create')->assertOk();
        }
        $this->get('/hr/employees/create')->assertOk();
        $this->post('/users/permissions', ['name' => 'custom.sales', 'display_name' => 'Sales access', 'role_ids' => []])
            ->assertRedirect('/users/permissions')->assertSessionHasNoErrors();
        $permission = DB::table('permissions')->where('accountBookId', $id)->where('name', 'travel.packages.view')->sole();
        $customPermission = DB::table('permissions')->where('accountBookId', $id)->where('name', 'custom.sales')->sole();
        $this->post('/users/roles', ['name' => 'SALES', 'display_name' => 'Sales', 'permission_ids' => [$permission->id, $customPermission->id]])
            ->assertRedirect('/users/roles')->assertSessionHasNoErrors();
        $role = Role::query()->where('accountBookId', $id)->where('name', 'SALES')->sole();
        $this->assertTrue($role->hasPermission('travel.packages.view'));

        Schema::table('AtlasEmployee', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable()->references('id')->on('User')->nullOnDelete();
            $table->date('created_at')->nullable();
        });
        $this->post('/hr/employees', ['employeeNo' => 'NEW-01', 'fullName' => 'New Employee', 'email' => 'new-employee@example.test',
            'employmentStatus' => 'ACTIVE', 'branchId' => null, 'citizenship' => 'MY'])
            ->assertRedirect('/modules/hr/employees')->assertSessionHasNoErrors();
        $employees = DB::table('AtlasEmployee')->where('accountBookId', $id);
        $this->post('/users/users', ['employee_id' => (clone $employees)->sole()->id, 'role_id' => $role->id])
            ->assertRedirect('/users/users')->assertSessionHasNoErrors();
        $employee = $employees->sole();
        $this->assertDatabaseHas('AtlasCompanyMembership', ['accountBookId' => $id, 'userId' => $employee->userId, 'role_id' => $role->id]);
        Mail::assertSent(UserAccessRequested::class, fn (UserAccessRequested $mail): bool => $mail->hasTo('new-employee@example.test'));

        $other = $this->agencies->id('agency-a');
        $foreignRole = Role::query()->where('accountBookId', $other)->where('name', 'ADMIN')->sole();
        $foreignPermission = DB::table('permissions')->where('accountBookId', $other)->where('name', 'travel.packages.view')->sole();
        $this->get('/users/roles/'.$foreignRole->id.'/edit')->assertNotFound();
        $this->get('/users/permissions/'.$foreignPermission->id.'/edit')->assertNotFound();
        $this->actingAs($this->agencies->user('user-a'), 'web')->withSession(['atlas_account_book_id' => $other]);
        $this->get('/users/roles/'.$role->id.'/edit')->assertNotFound();
        $this->get('/users/permissions/'.$permission->id.'/edit')->assertNotFound();
    }

    /** @return array{string, User, string} */
    private function pendingAdministrator(): array
    {
        $this->actingAs($this->operator, 'platform')->post('/platform/agencies', $this->form())->assertSessionHasNoErrors();
        $admin = User::query()->where('name', 'North Administrator')->sole();
        $agencyUrl = '/platform/agencies/'.$admin->accountBookId;

        return [$agencyUrl, $admin, basename(Mail::sent(UserAccessRequested::class)->sole()->setupUrl)];
    }

    public function test_resending_rotates_pending_token_without_creating_a_user_or_membership(): void
    {
        [$agencyUrl, $admin, $oldToken] = $this->pendingAdministrator();
        $users = User::query()->count();
        $memberships = DB::table('AtlasCompanyMembership')->count();
        $url = $agencyUrl.'/administrators/'.$admin->id.'/invitation/resend';
        $this->post($url)->assertRedirect($agencyUrl)->assertSessionHas('success', 'Administrator invitation resent.');
        $mail = Mail::sent(UserAccessRequested::class)->last();
        $newToken = basename($mail->setupUrl);
        $this->assertTrue($mail->hasTo($admin->email));
        $this->assertNotSame($oldToken, $newToken);
        $this->assertDatabaseCount('User', $users);
        $this->assertDatabaseCount('AtlasCompanyMembership', $memberships);
        $this->assertDatabaseCount('AtlasUserInvitation', 1);
        $audit = DB::table('platform_agency_audits')->where('action', 'invitation_resent')->sole();
        $this->assertSame($admin->accountBookId, $audit->account_book_id);
        $this->assertSame($this->operator->id, $audit->actor_user_id);
        $this->assertSame(['administrator_id' => $admin->id], json_decode($audit->changes, true));

        $password = ['password' => 'NewAgencyPassword123!', 'password_confirmation' => 'NewAgencyPassword123!'];
        $this->post('/account/setup/'.$oldToken, $password)->assertSessionHasErrors('invitation');
        $this->assertFalse($admin->fresh()->active);
        $this->post('/account/setup/'.$newToken, $password)->assertRedirect('/login');
        $this->assertTrue($admin->fresh()->active);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['userId' => $admin->id, 'accountBookId' => $admin->accountBookId, 'active' => true]);
        $this->assertDatabaseMissing('AtlasUserInvitation', ['userId' => $this->agencies->id('user-a')]);
    }

    public function test_expired_invitation_can_be_resent_only_for_its_own_active_agency(): void
    {
        [$agencyUrl, $admin, $oldToken] = $this->pendingAdministrator();
        $url = $agencyUrl.'/administrators/'.$admin->id.'/invitation/resend';
        DB::table('AtlasUserInvitation')->where('userId', $admin->id)->update(['expiresAt' => now()->subMinute()]);
        $this->get($agencyUrl)->assertInertia(fn (Assert $page) => $page->where('administrators.0.invitationStatus', 'Expired'));
        $this->post('/platform/agencies/'.$this->agencies->id('agency-a').'/administrators/'.$admin->id.'/invitation/resend')
            ->assertNotFound();
        DB::table('AccountBook')->where('id', $admin->accountBookId)->update(['active' => false]);
        $this->post($url)->assertSessionHasErrors('invitation');
        $this->assertDatabaseHas('AtlasUserInvitation', ['userId' => $admin->id, 'tokenHash' => hash('sha256', $oldToken)]);
        Mail::assertSentCount(1);

        DB::table('AccountBook')->where('id', $admin->accountBookId)->update(['active' => true]);
        $this->post($url)->assertSessionHas('success');
        $this->get($agencyUrl)->assertInertia(fn (Assert $page) => $page->where('administrators.0.invitationStatus', 'Pending'));
    }

    public function test_mail_failure_reports_retry_and_keeps_the_audited_rotation(): void
    {
        [$agencyUrl, $admin, $oldToken] = $this->pendingAdministrator();
        $pendingMail = Mockery::mock(PendingMail::class);
        $pendingMail->shouldReceive('send')->once()->andThrow(new TransportException('SMTP unavailable'));
        Mail::shouldReceive('to')->once()->with($admin->email)->andReturn($pendingMail);
        $this->post($agencyUrl.'/administrators/'.$admin->id.'/invitation/resend')
            ->assertRedirect($agencyUrl)->assertSessionHas('status', 'The new invitation could not be delivered. The old link is invalid. Resend the invitation to try again.');
        $this->assertDatabaseMissing('AtlasUserInvitation', ['userId' => $admin->id, 'tokenHash' => hash('sha256', $oldToken)]);
        $this->assertDatabaseHas('platform_agency_audits', ['account_book_id' => $admin->accountBookId, 'action' => 'invitation_resent']);
        $this->get($agencyUrl)->assertInertia(fn (Assert $page) => $page->where('administrators.0.invitationStatus', 'Pending'));
    }

    public function test_duplicate_codes_are_rejected_regardless_of_case_and_spacing(): void
    {
        $this->actingAs($this->operator, 'platform')->post('/platform/agencies', $this->form(' agency-a '))
            ->assertSessionHasErrors('code');
        $this->assertDatabaseCount('AccountBook', 3);
        $this->assertDatabaseCount('platform_agency_audits', 0);
        Mail::assertNothingSent();
    }

    public function test_audit_failure_rolls_back_all_onboarding_records(): void
    {
        $tables = ['AccountBook', 'User', 'AtlasCompanyMembership', 'roles', 'permissions', 'permission_role', 'AtlasUserInvitation'];
        $counts = array_map(fn (string $table): int => DB::table($table)->count(), $tables);
        DB::unprepared("CREATE TRIGGER reject_agency_audit BEFORE INSERT ON platform_agency_audits BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END;");
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->operator, 'platform')->post('/platform/agencies', $this->form());
            $this->fail('Agency creation must fail if the audit cannot be written.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Audit unavailable', $exception->getMessage());
        }
        $this->assertSame($counts, array_map(fn (string $table): int => DB::table($table)->count(), $tables));
        Mail::assertNothingSent();
    }

    public function test_platform_owner_can_load_and_save_the_agency_profile_without_changing_code_or_relationships(): void
    {
        $id = $this->agencies->id('agency-a');
        $url = '/platform/agencies/'.$id;
        $this->actingAs($this->operator, 'platform')->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Platform/Agency')
                ->where('agency.id', $id)->where('agency.code', 'AGENCY-A')
                ->has('agency.name')->has('agency.tin')->has('agency.brn')->has('agency.industryCode'));

        $this->from($url)->patch($url, ['name' => ''])->assertRedirect($url)->assertSessionHasErrors('name');
        $this->assertDatabaseCount('platform_agency_audits', 0);

        $this->patch($url, [
            'name' => 'Updated Agency', 'tin' => 'TIN123', 'brn' => 'BRN123', 'industryCode' => '79110',
            'active' => false, 'code' => 'FORGED', 'is_platform_owner' => true,
        ])->assertRedirect($url)->assertSessionHas('success', 'Agency profile saved.');
        $this->assertDatabaseHas('AccountBook', ['id' => $id, 'name' => 'Updated Agency', 'code' => 'AGENCY-A', 'active' => true, 'tin' => 'TIN123']);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Platform/Agency')
            ->where('agency.id', $id)->where('agency.name', 'Updated Agency')->where('agency.code', 'AGENCY-A')
            ->where('agency.tin', 'TIN123')->where('agency.brn', 'BRN123')->where('agency.industryCode', '79110'));
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => $this->agencies->id('membership-a'), 'accountBookId' => $id]);
        $this->assertDatabaseHas('AtlasEmployee', ['id' => $this->agencies->id('employee-a'), 'accountBookId' => $id]);
        $audit = DB::table('platform_agency_audits')->where('account_book_id', $id)->sole();
        $this->assertSame('profile_updated', $audit->action);
        $this->assertSame($this->operator->id, $audit->actor_user_id);
        $this->assertSame('Updated Agency', json_decode($audit->changes, true)['name']['to']);
    }

    public function test_suspension_blocks_existing_sessions_and_reactivation_restores_only_active_memberships(): void
    {
        $id = $this->agencies->id('agency-a');
        $url = '/platform/agencies/'.$id.'/status';
        $user = $this->agencies->user('user-a');
        $this->actingAs($user, 'web')->get('/profile')->assertOk();
        $this->actingAs($this->operator, 'platform')->put($url, ['active' => false])->assertRedirect();
        $this->get('/profile')->assertForbidden();
        $this->assertDatabaseHas('User', ['id' => $user->id, 'active' => true]);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => $this->agencies->id('membership-a'), 'active' => true]);
        $this->assertDatabaseHas('AtlasEmployee', ['id' => $this->agencies->id('employee-a'), 'accountBookId' => $id]);
        $this->actingAs($this->agencies->user('user-b'), 'web')->withSession(['atlas_account_book_id' => $this->agencies->id('agency-b')])
            ->get('/profile')->assertOk();
        $this->actingAs($this->operator, 'platform')->put($url, ['active' => true])->assertRedirect();
        $this->actingAs($user, 'web')->withSession(['atlas_account_book_id' => $id])->get('/profile')->assertOk();
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-a'))->update(['active' => false]);
        $this->get('/profile')->assertForbidden();
        $this->assertEqualsCanonicalizing(['suspended', 'reactivated'], DB::table('platform_agency_audits')->where('account_book_id', $id)->pluck('action')->all());
    }

    public function test_guests_and_agency_admins_cannot_use_platform_management_routes(): void
    {
        $url = '/platform/agencies/'.$this->agencies->id('agency-a');
        $resend = $url.'/administrators/'.$this->agencies->id('user-a').'/invitation/resend';
        $this->get('/platform')->assertRedirect('/platform/login');
        $this->post($resend)->assertRedirect('/platform/login');
        $this->actingAs($this->agencies->user('user-a'), 'web');
        $this->get($url)->assertRedirect('/platform/login');
        $this->post('/platform/agencies', $this->form())->assertRedirect('/platform/login');
        $this->patch($url, ['name' => 'Forged'])->assertRedirect('/platform/login');
        $this->put($url.'/status', ['active' => false])->assertRedirect('/platform/login');
        $this->post($resend)->assertRedirect('/platform/login');
        $this->actingAs($this->agencies->user('user-a'), 'platform')->put($url.'/status', ['active' => false])->assertForbidden();
        $this->patch($url, ['name' => 'Forged'])->assertForbidden();
        $this->post($resend)->assertForbidden();
        $this->assertDatabaseCount('platform_agency_audits', 0);
        $this->assertDatabaseCount('AccountBook', 3);
        $this->actingAs($this->operator, 'platform')->delete($url)->assertStatus(405);
    }
}
