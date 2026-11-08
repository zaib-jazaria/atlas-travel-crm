<?php

namespace Tests\Feature;

use App\Mail\UserAccessRequested;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Assistant\AssistantActorResolver;
use App\Services\Assistant\AssistantDomainActions;
use App\Support\AccessPermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class UserAdministrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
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
            $table->string('email')->unique();
            $table->string('passwordHash');
            $table->string('role');
            $table->string('accountBookId');
            $table->boolean('active')->default(true);
            $table->timestamp('createdAt')->nullable();
            $table->timestamp('updatedAt')->nullable();
        });
        Schema::create('AtlasCompanyMembership', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('userId');
            $table->string('accountBookId');
            $table->string('role');
            $table->boolean('active')->default(true);
            $table->timestamp('createdAt')->nullable();
        });
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id');
            $table->string('accountBookId');
            $table->string('userId')->nullable();
            $table->string('fullName');
            $table->string('employeeNo')->nullable();
            $table->string('email')->nullable();
            $table->string('employmentStatus');
        });
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('accountBookId');
            $table->text('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
        });
        foreach (['2026_10_22_181137_create_roles_and_permissions_tables.php', '2026_10_22_181139_add_role_id_to_user_table.php', '2026_10_22_182420_add_access_profile_to_roles_table.php', '2026_10_22_185641_remove_access_profile_from_roles_table.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        (require database_path('migrations/2026_11_04_183238_create_atlas_user_invitations_table.php'))->up();
        DB::table('AccountBook')->insert([
            ['id' => 'company', 'name' => 'Company', 'code' => 'COMP', 'baseCurrency' => 'MYR'],
            ['id' => 'other', 'name' => 'Other', 'code' => 'OTHER', 'baseCurrency' => 'MYR'],
        ]);
        DB::table('User')->insert(['id' => 'admin', 'name' => 'Administrator', 'email' => 'admin@atlascrm.com',
            'passwordHash' => Hash::make('ExistingPassword123!'), 'role' => 'VIEWER', 'accountBookId' => 'company']);
        foreach (['sales' => 'Sales User', 'colleague' => 'New Colleague', 'invited' => 'Invited User'] as $code => $name) {
            DB::table('AtlasEmployee')->insert(['id' => $code, 'employeeNo' => strtoupper($code), 'fullName' => $name, 'email' => $code.'@example.test', 'accountBookId' => 'company', 'employmentStatus' => 'ACTIVE']);
        }
        $this->seed(RolePermissionSeeder::class);
        $this->actingAs(User::query()->findOrFail('admin'));
    }

    public function test_administrator_seeder_assigns_admin_and_every_permission_without_changing_password(): void
    {
        $admin = User::query()->findOrFail('admin');
        $this->assertSame('ADMIN', $admin->assignedRole->name);
        $this->assertSame('ADMIN', $admin->role);
        $this->assertTrue(Hash::check('ExistingPassword123!', $admin->passwordHash));
        $this->assertSame(Permission::query()->count(), $admin->assignedRole->permissions()->count());
        $this->assertDatabaseHas('AtlasCompanyMembership', ['userId' => 'admin', 'role' => 'ADMIN']);
        $this->seed(RolePermissionSeeder::class);
        $this->assertSame(Permission::query()->count(), $admin->assignedRole->permissions()->count());
    }

    public function test_admin_can_open_all_listings_and_create_forms(): void
    {
        foreach (['users', 'roles', 'permissions'] as $section) {
            $this->get('/users/'.$section)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Settings/AccessIndex')->where('section', $section)->where('atlas.canManageUsers', true));
            $this->get('/users/'.$section.'/create')->assertOk();
        }
    }

    public function test_disabled_inactivity_logout_is_shared_and_explicit_logout_still_works(): void
    {
        config(['session.idle_logout_minutes' => 0]);
        $this->get('/users/users')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('atlas.inactivityTimeoutMinutes', 0));
        $this->assertAuthenticated();
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->get('/users/users')->assertRedirect('/login');
    }

    public function test_admin_can_create_and_update_user_without_resetting_an_unchanged_password(): void
    {
        $role = Role::query()->where('name', 'TICKETING')->sole();
        $this->post('/users/users', ['employee_id' => 'sales', 'name' => 'Sales User', 'email' => 'SALES@example.test', 'role_id' => $role->id,
            'active' => true, 'password' => 'NewPassword123!', 'password_confirmation' => 'NewPassword123!'])
            ->assertRedirect('/users/users')->assertSessionHasNoErrors();
        $user = User::query()->where('email', 'sales@example.test')->sole();
        $hash = $user->passwordHash;
        $this->assertFalse(Hash::check('NewPassword123!', $hash));
        $this->assertFalse($user->active);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['userId' => $user->id, 'active' => false]);
        Mail::assertSent(UserAccessRequested::class, fn (UserAccessRequested $mail): bool => $mail->hasTo('sales@example.test')
            && $mail->recipientName === 'Sales User' && $mail->companyName === 'Company' && $mail->roleName === $role->display_name);
        $this->assertSame('CLERK', $user->role);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['userId' => $user->id, 'role' => 'CLERK']);
        $this->get('/users/users/'.$user->id.'/edit')->assertOk();
        $this->put('/users/users/'.$user->id, ['name' => 'Updated User', 'email' => 'sales@example.test',
            'role_id' => $role->id, 'active' => false, 'password' => '', 'password_confirmation' => ''])
            ->assertRedirect('/users/users')->assertSessionHasNoErrors();
        $this->assertSame($hash, $user->fresh()->passwordHash);
        $this->assertFalse($user->fresh()->active);
        $this->put('/users/users/'.$user->id, ['name' => 'Updated User', 'email' => 'sales@example.test',
            'role_id' => $role->id, 'active' => true, 'password' => 'ChangedPassword123!', 'password_confirmation' => 'ChangedPassword123!'])
            ->assertRedirect('/users/users')->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('ChangedPassword123!', $user->fresh()->passwordHash));
    }

    public function test_send_request_accepts_the_visible_fields_and_sends_a_welcome_email(): void
    {
        $role = Role::query()->where('name', 'TICKETING')->sole();
        $this->post('/users/users', ['employee_id' => 'colleague', 'name' => 'New Colleague', 'email' => 'COLLEAGUE@example.test', 'role_id' => $role->id])
            ->assertRedirect('/users/users')->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Invitation email sent. The account is pending setup.');
        $this->assertDatabaseHas('User', ['email' => 'colleague@example.test', 'active' => false]);
        Mail::assertSent(UserAccessRequested::class, 1);
        $mail = new UserAccessRequested('New Colleague', 'Company', $role->display_name, 'Administrator', 'https://example.test/account/setup/token');
        $mail->assertSeeInHtml('Welcome, New Colleague!');
        $mail->assertSeeInHtml('Create my password');
        $mail->assertSeeInHtml('https://example.test/account/setup/token');
        $mail->assertSeeInText('Company');
    }

    public function test_email_failure_rolls_back_the_new_account_and_allows_retry(): void
    {
        $pendingMail = Mockery::mock(PendingMail::class);
        $pendingMail->shouldReceive('send')->once()->andThrow(new TransportException('SMTP unavailable'));
        Mail::shouldReceive('to')->once()->with('colleague@example.test')->andReturn($pendingMail);
        $this->post('/users/users', ['employee_id' => 'colleague', 'name' => 'New Colleague', 'email' => 'colleague@example.test',
            'role_id' => Role::query()->where('name', 'TICKETING')->sole()->id])
            ->assertSessionHasErrors('email');
        $this->assertDatabaseMissing('User', ['email' => 'colleague@example.test']);
        $this->assertSame(1, DB::table('AtlasCompanyMembership')->count());
    }

    public function test_invitation_is_public_and_activates_only_the_invited_account_once(): void
    {
        $this->post('/users/users', ['employee_id' => 'invited', 'name' => 'Invited User', 'email' => 'invited@example.test',
            'role_id' => Role::query()->where('name', 'TICKETING')->sole()->id])->assertSessionHasNoErrors();
        $mail = Mail::sent(UserAccessRequested::class)->sole();
        $path = parse_url($mail->setupUrl, PHP_URL_PATH);
        $token = basename($path);
        $this->assertSame(64, strlen($token));
        $this->assertSame(hash('sha256', $token), DB::table('AtlasUserInvitation')->value('tokenHash'));
        $user = User::query()->where('email', 'invited@example.test')->sole();
        DB::table('AtlasCompanyMembership')->insert(['id' => 'other-invitation-membership', 'userId' => $user->id,
            'accountBookId' => 'other', 'role' => 'CLERK', 'active' => false]);
        $this->app['auth']->guard()->logout();
        $this->get($path)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Auth/SetupPassword')->where('recipient.email', 'invited@example.test'));
        $this->post($path, ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->assertFalse($user->fresh()->active);
        $password = ['password' => 'MySecurePassword123!', 'password_confirmation' => 'MySecurePassword123!'];
        $this->post($path, $password)->assertRedirect('/login')->assertSessionHasNoErrors();
        $this->assertTrue($user->fresh()->active);
        $this->assertTrue(Hash::check($password['password'], $user->fresh()->passwordHash));
        $this->assertDatabaseHas('AtlasCompanyMembership', ['userId' => $user->id, 'accountBookId' => 'company', 'active' => true]);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => 'other-invitation-membership', 'active' => false]);
        $this->assertNotNull(DB::table('AtlasUserInvitation')->value('acceptedAt'));
        $this->post($path, $password)->assertSessionHasErrors('invitation');
        $this->get($path)->assertInertia(fn (AssertableInertia $page) => $page->where('recipient', null));
    }

    public function test_invitation_rejects_invalid_expired_and_changed_recipient_links(): void
    {
        $this->post('/users/users', ['employee_id' => 'invited', 'name' => 'Invited User', 'email' => 'invited@example.test',
            'role_id' => Role::query()->where('name', 'TICKETING')->sole()->id])->assertSessionHasNoErrors();
        $path = parse_url(Mail::sent(UserAccessRequested::class)->sole()->setupUrl, PHP_URL_PATH);
        $this->app['auth']->guard()->logout();
        $password = ['password' => 'MySecurePassword123!', 'password_confirmation' => 'MySecurePassword123!'];
        $this->post('/account/setup/'.str_repeat('0', 64), $password)->assertSessionHasErrors('invitation');
        DB::table('AtlasUserInvitation')->update(['expiresAt' => now()->subMinute()]);
        $this->post($path, $password)->assertSessionHasErrors('invitation');
        $this->get($path)->assertInertia(fn (AssertableInertia $page) => $page->where('recipient', null));
        DB::table('AtlasUserInvitation')->update(['expiresAt' => now()->addHour()]);
        DB::table('User')->where('email', 'invited@example.test')->update(['email' => 'changed@example.test']);
        $this->post($path, $password)->assertSessionHasErrors('invitation');
        $this->assertDatabaseHas('User', ['email' => 'changed@example.test', 'active' => false]);
    }

    public function test_employee_selection_uses_stored_details_and_links_the_account(): void
    {
        $this->get('/users/users/create')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('employees', 3)->where('employees.0.employeeNo', 'COLLEAGUE'));
        $this->post('/users/users', ['employee_id' => 'sales', 'name' => 'Tampered', 'email' => 'wrong@example.test',
            'role_id' => Role::query()->where('name', 'TICKETING')->sole()->id])->assertSessionHasNoErrors();
        $user = User::query()->where('email', 'sales@example.test')->sole();
        $this->assertSame('Sales User', $user->name);
        $this->assertDatabaseHas('AtlasEmployee', ['id' => 'sales', 'userId' => $user->id]);
        $this->post('/users/users', ['employee_id' => 'sales'])->assertSessionHasErrors('employee_id');
        DB::table('AtlasEmployee')->where('id', 'colleague')->update(['accountBookId' => 'other']);
        $this->post('/users/users', ['employee_id' => 'colleague'])->assertSessionHasErrors('employee_id');
        DB::table('AtlasEmployee')->where('id', 'invited')->update(['email' => null]);
        $this->post('/users/users', ['employee_id' => 'invited', 'email' => 'override@example.test',
            'role_id' => Role::query()->where('name', 'TICKETING')->sole()->id])->assertSessionHasErrors('email');
        Mail::assertSent(UserAccessRequested::class, 1);
    }

    public function test_employee_dropdown_excludes_linked_employees_including_pending_accounts(): void
    {
        DB::table('User')->insert(['id' => 'linked-user', 'name' => 'Linked User', 'email' => 'linked@example.test',
            'passwordHash' => 'unused', 'role' => 'CLERK', 'accountBookId' => 'company']);
        DB::table('AtlasEmployee')->where('id', 'sales')->update(['userId' => 'linked-user']);
        $this->get('/users/users/create')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('employees', 2)->where('employees.0.id', 'colleague')->where('employees.1.id', 'invited'));

        $this->post('/users/users', ['employee_id' => 'colleague',
            'role_id' => Role::query()->where('name', 'TICKETING')->sole()->id])->assertSessionHasNoErrors();
        $this->assertFalse(User::query()->where('email', 'colleague@example.test')->sole()->active);
        $this->get('/users/users/create')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('employees', 1)->where('employees.0.id', 'invited'));
        $this->post('/users/users', ['employee_id' => 'sales'])->assertSessionHasErrors('employee_id');
    }

    public function test_user_linked_to_an_inactive_employee_cannot_be_enabled(): void
    {
        $role = Role::query()->where('name', 'TICKETING')->sole();
        $this->post('/users/users', ['employee_id' => 'sales', 'role_id' => $role->id])->assertSessionHasNoErrors();
        $user = User::query()->where('email', 'sales@example.test')->sole();
        DB::table('AtlasEmployee')->where('id', 'sales')->update(['employmentStatus' => 'TERMINATED']);
        $this->put('/users/users/'.$user->id, ['name' => $user->name, 'email' => $user->email,
            'role_id' => $role->id, 'active' => true])->assertSessionHasErrors('active');
        $this->assertFalse($user->fresh()->active);
    }

    public function test_validation_and_self_lockout_protection(): void
    {
        $this->post('/users/users', [])->assertSessionHasErrors('employee_id');
        $this->put('/users/users/admin', ['name' => 'Administrator', 'email' => 'admin@atlascrm.com',
            'role_id' => Role::query()->where('name', 'TICKETING')->sole()->id, 'active' => false])
            ->assertSessionHasErrors('role_id');
        $this->assertTrue(User::query()->findOrFail('admin')->active);
    }

    public function test_admin_can_create_and_update_roles_with_permission_assignments(): void
    {
        $permission = Permission::query()->where('name', 'travel.packages.view')->sole();
        $this->post('/users/roles', ['name' => 'sales_team', 'display_name' => 'Sales team', 'description' => 'Sales',
            'permission_ids' => [$permission->id]])->assertRedirect('/users/roles');
        $role = Role::query()->where('name', 'SALES_TEAM')->sole();
        $this->assertTrue($role->hasPermission($permission->name));
        $this->get('/users/roles/'.$role->id.'/edit')->assertOk();
        $this->put('/users/roles/'.$role->id, ['name' => 'SALES_TEAM', 'display_name' => 'Sales agents',
            'description' => '', 'permission_ids' => []])->assertRedirect('/users/roles');
        $this->assertFalse($role->hasPermission($permission->name));
        $this->assertArrayNotHasKey('access_profile', $role->fresh()->getAttributes());
    }

    public function test_role_changes_do_not_replace_company_memberships(): void
    {
        $role = Role::factory()->create(['name' => 'SALES']);
        DB::table('User')->insert(['id' => 'sales', 'name' => 'Sales', 'email' => 'sales@example.test', 'role_id' => $role->id,
            'passwordHash' => 'hash', 'role' => 'CLERK', 'accountBookId' => 'company']);
        DB::table('AtlasCompanyMembership')->insert([
            ['id' => 'sales-home', 'userId' => 'sales', 'accountBookId' => 'company', 'role' => 'CLERK'],
            ['id' => 'sales-other', 'userId' => 'sales', 'accountBookId' => 'other', 'role' => 'ACCOUNTANT'],
        ]);
        $this->put('/users/roles/'.$role->id, ['name' => 'SALES', 'display_name' => 'Sales',
            'description' => '', 'permission_ids' => []])->assertRedirect('/users/roles');
        $this->assertDatabaseHas('User', ['id' => 'sales', 'role' => 'CLERK']);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => 'sales-home', 'role' => 'CLERK']);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => 'sales-other', 'role' => 'ACCOUNTANT']);
    }

    public function test_non_admin_role_cannot_manage_role_definitions_even_with_delegated_permissions(): void
    {
        $role = Role::factory()->create();
        $role->permissions()->sync(Permission::query()->where('name', 'users.roles.view')->pluck('id'));
        DB::table('User')->where('id', 'admin')->update(['role_id' => $role->id, 'role' => 'VIEWER']);
        DB::table('AtlasCompanyMembership')->where('userId', 'admin')->update(['role' => 'VIEWER']);
        $this->actingAs(User::query()->findOrFail('admin'));
        $this->get('/users/roles')->assertForbidden();
        $this->get('/users/roles/create')->assertForbidden();
        $this->get('/users/users')->assertForbidden();
        $this->post('/users/roles', [])->assertForbidden();
        $role->permissions()->sync(Permission::query()->where('name', 'users.roles.manage')->pluck('id'));
        $this->get('/users/roles/create')->assertForbidden();
    }

    public function test_ticketing_can_view_only_its_own_user_account_with_delegated_permission(): void
    {
        $role = Role::query()->where('name', 'TICKETING')->sole();
        $role->permissions()->syncWithoutDetaching(Permission::query()->where('name', 'users.users.view')->pluck('id'));
        DB::table('User')->insert(['id' => 'ticketing', 'name' => 'Ticketing Agent', 'email' => 'ticketing@example.test',
            'passwordHash' => 'unused', 'accountBookId' => 'company', 'role_id' => $role->id, 'role' => 'CLERK', 'active' => true]);
        $ticketing = User::query()->findOrFail('ticketing');

        $this->actingAs($ticketing)->get('/users/users')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/AccessIndex')->where('canManage', false)
            ->has('records.data', 1)->where('records.data.0.id', $ticketing->id));
        $this->get('/users/users?search=admin')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('records.data', 0));
        $this->get('/users/users/'.$ticketing->id)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/UserDetails')->where('record.id', $ticketing->id));
        $this->get('/users/users/admin')->assertNotFound();
        $this->get('/users/users/create')->assertForbidden();
    }

    public function test_leave_approval_and_rejection_require_independent_permissions(): void
    {
        $role = Role::factory()->create();
        DB::table('User')->where('id', 'admin')->update(['role_id' => $role->id, 'role' => 'VIEWER']);
        $this->actingAs(User::query()->findOrFail('admin'));

        foreach (['approve' => 'APPROVED', 'reject' => 'REJECTED'] as $action => $decision) {
            $role->permissions()->sync(Permission::query()->where('name', 'hr.leave.'.$action)->pluck('id'));
            $otherDecision = $decision === 'APPROVED' ? 'REJECTED' : 'APPROVED';

            $this->postJson('/hr/leave/example/decision', ['decision' => $otherDecision])->assertForbidden();
            $this->postJson('/hr/leave/example/decision', ['decision' => $decision, 'reason' => ['invalid']])
                ->assertUnprocessable()->assertJsonValidationErrors('reason');
        }
    }

    public function test_custom_role_can_manage_packages_using_only_its_permissions(): void
    {
        $role = Role::factory()->create();
        $role->permissions()->sync(Permission::query()->where('name', 'travel.packages.manage')->pluck('id'));
        DB::table('User')->where('id', 'admin')->update(['role_id' => $role->id, 'role' => 'VIEWER']);
        DB::table('AtlasCompanyMembership')->where('userId', 'admin')->update(['role' => 'VIEWER']);
        $this->actingAs(User::query()->findOrFail('admin'));
        $this->get('/travel/packages/create')->assertOk();
        $this->get('/users/users')->assertForbidden();
        $role->permissions()->sync(Permission::query()->where('name', 'travel.packages.view')->pluck('id'));
        $this->get('/travel/packages/create')->assertForbidden();
    }

    public function test_department_roles_block_other_module_urls_and_assistant_actions(): void
    {
        foreach (['TICKETING' => 'leave.apply.v1', 'ACCOUNTANT' => 'booking.confirm.v1', 'HR' => 'payment.record_receipt.v1'] as $name => $action) {
            $role = Role::query()->where('name', $name)->sole();
            DB::table('User')->where('id', 'admin')->update(['role_id' => $role->id, 'role' => AccessPermissions::legacyRole($name)]);
            $user = User::query()->findOrFail('admin');
            $this->actingAs($user);
            foreach (array_diff(['travel', 'finance', 'hr', 'settings'], [match ($name) {
                'TICKETING' => 'travel', 'ACCOUNTANT' => 'finance', 'HR' => 'hr',
            }]) as $module) {
                $this->get('/modules/'.$module)->assertForbidden();
            }
            $this->get('/users/users')->assertForbidden();
            $actor = app(AssistantActorResolver::class)->resolve($user->id, 'company');
            $this->assertTrue($actor->allowsPermission('use-assistant'));
            try {
                app(AssistantDomainActions::class)->authorize($action, $actor, []);
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());

                continue;
            }
            $this->fail($name.' must not execute assistant actions for another department.');
        }
    }

    public function test_company_membership_resolves_removed_legacy_role_to_ticketing(): void
    {
        DB::table('AtlasCompanyMembership')->insert(['id' => 'other-membership', 'userId' => 'admin',
            'accountBookId' => 'other', 'role' => 'CLERK', 'active' => true]);
        $this->withSession(['atlas_account_book_id' => 'other'])->get('/travel/packages/create')->assertOk();
        $this->get('/modules/finance')->assertForbidden();
        $this->get('/users/users')->assertForbidden();
    }

    public function test_old_settings_user_listing_redirects_to_users(): void
    {
        $this->get('/modules/settings/team')->assertRedirect('/users/users');
    }

    public function test_new_and_updated_permissions_always_include_admin(): void
    {
        $clerk = Role::query()->where('name', 'TICKETING')->sole();
        $this->post('/users/permissions', ['name' => 'travel.special.view', 'display_name' => 'View special travel',
            'description' => '', 'role_ids' => [$clerk->id]])->assertRedirect('/users/permissions');
        $permission = Permission::query()->where('name', 'travel.special.view')->sole();
        $this->assertEqualsCanonicalizing(['ADMIN', 'TICKETING'], $permission->roles()->pluck('name')->all());
        $this->get('/users/permissions/'.$permission->id.'/edit')->assertOk();
        $this->put('/users/permissions/'.$permission->id, ['name' => $permission->name, 'display_name' => 'Updated label',
            'description' => '', 'role_ids' => []])->assertRedirect('/users/permissions');
        $this->assertEqualsCanonicalizing(['ADMIN'], $permission->roles()->pluck('name')->all());
    }

    public function test_non_admin_and_cross_company_access_is_denied(): void
    {
        DB::table('User')->where('id', 'admin')->update(['role_id' => Role::query()->where('name', 'TICKETING')->sole()->id, 'role' => 'CLERK']);
        DB::table('AtlasCompanyMembership')->where('userId', 'admin')->update(['role' => 'CLERK']);
        $this->actingAs(User::query()->findOrFail('admin'));
        foreach (['users', 'roles', 'permissions'] as $section) {
            $this->get('/users/'.$section)->assertForbidden();
            $this->post('/users/'.$section, [])->assertForbidden();
        }
        $this->seed(RolePermissionSeeder::class);
        $this->actingAs(User::query()->findOrFail('admin'));
        DB::table('User')->insert(['id' => 'foreign', 'name' => 'Foreign', 'email' => 'foreign@example.test',
            'passwordHash' => 'hash', 'role' => 'ADMIN', 'accountBookId' => 'other']);
        $this->get('/users/users/foreign/edit')->assertNotFound();
        $this->put('/users/users/foreign', [])->assertNotFound();
    }

    public function test_removing_module_permission_blocks_direct_module_urls(): void
    {
        $role = Role::query()->where('name', 'TICKETING')->sole();
        $role->permissions()->sync([]);
        DB::table('User')->where('id', 'admin')->update(['role_id' => $role->id, 'role' => 'CLERK']);
        DB::table('AtlasCompanyMembership')->where('userId', 'admin')->update(['role' => 'CLERK']);
        $this->actingAs(User::query()->findOrFail('admin'))->get('/modules/travel')->assertForbidden();
        $role->permissions()->sync(Permission::query()->where('name', 'travel.packages.view')->pluck('id'));
        $this->get('/travel/packages/create')->assertForbidden();
    }

    public function test_admin_cannot_remove_its_full_permission_set_or_rename_system_keys(): void
    {
        $admin = Role::query()->where('name', 'ADMIN')->sole();
        $admin->permissions()->detach();

        $this->get('/users/roles/'.$admin->id.'/edit')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('record.permission_ids', Permission::query()->count()));
        $this->put('/users/roles/'.$admin->id, ['name' => 'ADMIN', 'display_name' => 'Administrator',
            'description' => ''])->assertRedirect('/users/roles');
        $this->assertSame(Permission::query()->count(), $admin->permissions()->count());
        $permission = Permission::query()->where('name', 'travel.view')->sole();
        $this->put('/users/permissions/'.$permission->id, ['name' => 'renamed', 'display_name' => 'Travel',
            'role_ids' => []])->assertSessionHasErrors('name');
    }
}
