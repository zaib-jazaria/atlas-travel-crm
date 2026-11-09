<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PlatformOwnerAccessService;
use App\Services\Auth\UserIdentityProtection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\TestCase;

class PlatformOwnerAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Schema::create('AccountBook', function (Blueprint $table): void {
            $table->text('id')->primary();
            $table->text('name');
            $table->text('code');
            $table->boolean('active')->default(true);
            $table->timestamp('createdAt');
        });
        Schema::create('User', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('passwordHash');
            $table->string('role');
            $table->string('accountBookId')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('createdAt')->nullable();
            $table->timestamp('updatedAt')->nullable();
        });
        DB::table('User')->insert(['id' => 'existing-user', 'name' => 'Existing User', 'email' => 'existing@example.test',
            'passwordHash' => Hash::make('ExistingPassword123!'), 'role' => 'ADMIN', 'accountBookId' => 'existing-agency',
            'createdAt' => '2026-01-01 00:00:00', 'updatedAt' => '2026-01-01 00:00:00']);
        (require database_path('migrations/2026_11_08_072633_add_is_platform_owner_to_user_table.php'))->up();
        (require database_path('migrations/2026_11_08_073835_create_platform_access_audits_table.php'))->up();
    }

    public function test_migration_defaults_existing_and_new_users_to_no_platform_access_without_changing_identity(): void
    {
        $user = User::query()->findOrFail('existing-user');
        $this->assertFalse($user->is_platform_owner);
        $this->assertFalse($user->isPlatformOwner());
        $this->assertTrue(Hash::check('ExistingPassword123!', $user->passwordHash));
        $this->assertSame('existing-agency', $user->accountBookId);
        $this->assertSame('ADMIN', $user->role);
        $this->assertSame('2026-01-01 00:00:00', $user->updatedAt->format('Y-m-d H:i:s'));
        DB::table('User')->insert(['id' => 'new-user', 'name' => 'New User', 'email' => 'new@example.test', 'passwordHash' => 'unused', 'role' => 'OWNER']);
        $this->assertFalse(User::query()->findOrFail('new-user')->is_platform_owner);
    }

    public function test_agency_admin_owner_and_department_roles_cannot_access_platform(): void
    {
        foreach (['ADMIN', 'OWNER', 'ACCOUNTANT', 'CLERK', 'VIEWER', 'HR', 'TICKETING', 'PLATFORM_OWNER'] as $role) {
            DB::table('User')->where('id', 'existing-user')->update(['role' => $role]);
            $user = User::query()->findOrFail('existing-user');
            $this->actingAs($user, 'platform')->get('/platform')->assertForbidden();
            $this->assertFalse(Gate::forUser($user)->allows('access-platform'));
        }
    }

    public function test_an_agency_role_permission_cannot_grant_platform_access(): void
    {
        (require database_path('migrations/2026_10_22_181137_create_roles_and_permissions_tables.php'))->up();
        (require database_path('migrations/2026_10_22_181139_add_role_id_to_user_table.php'))->up();
        $role = Role::query()->create(['name' => 'ADMIN', 'display_name' => 'Admin']);
        $permission = Permission::query()->create(['name' => 'access-platform', 'display_name' => 'Attempted platform grant']);
        DB::table('permission_role')->insert(['role_id' => $role->id, 'permission_id' => $permission->id]);
        DB::table('User')->where('id', 'existing-user')->update(['role_id' => $role->id]);
        $user = User::query()->findOrFail('existing-user');
        $this->assertDatabaseHas('permission_role', ['role_id' => $role->id, 'permission_id' => $permission->id]);
        $this->actingAs($user, 'platform')->get('/platform')->assertForbidden();
    }

    public function test_explicit_platform_owner_can_access_without_agency_membership_and_without_changing_agency_role(): void
    {
        DB::table('User')->where('id', 'existing-user')->update(['is_platform_owner' => true, 'role' => 'VIEWER', 'accountBookId' => null]);
        $user = User::query()->findOrFail('existing-user');
        $this->actingAs($user, 'platform')->get('/platform')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Platform/Index')->where('operator.name', 'Existing User')->missing('operator.passwordHash'));
        $this->assertTrue(Gate::forUser($user)->allows('access-platform'));
        $this->assertSame('VIEWER', $user->fresh()->role);
        $this->assertNull($user->fresh()->accountBookId);
    }

    public function test_guests_cannot_access_platform(): void
    {
        $this->get('/platform')->assertRedirect('/platform/login');
        $this->getJson('/platform')->assertUnauthorized();
    }

    public function test_revoked_or_disabled_platform_access_is_rechecked_against_the_database(): void
    {
        DB::table('User')->where('id', 'existing-user')->update(['is_platform_owner' => true, 'accountBookId' => null]);
        $user = User::query()->findOrFail('existing-user');
        $this->actingAs($user, 'platform')->get('/platform')->assertOk();
        DB::table('User')->where('id', $user->id)->update(['is_platform_owner' => false]);
        $this->get('/platform')->assertForbidden();
        DB::table('User')->where('id', $user->id)->update(['is_platform_owner' => true, 'active' => false]);
        $this->get('/platform')->assertForbidden();
    }

    public function test_query_and_session_flags_cannot_grant_platform_access(): void
    {
        $this->actingAs(User::query()->findOrFail('existing-user'), 'platform')
            ->withSession(['is_platform_owner' => true, 'platform_owner' => true, 'role' => 'PLATFORM_OWNER'])
            ->get('/platform?is_platform_owner=1&role=PLATFORM_OWNER')->assertForbidden();
    }

    public function test_platform_owner_can_log_in_through_separate_platform_guard(): void
    {
        DB::table('User')->where('id', 'existing-user')->update(['is_platform_owner' => true, 'accountBookId' => null]);
        $this->post('/platform/login', ['email' => 'existing@example.test', 'password' => 'ExistingPassword123!'])->assertRedirect('/platform');
        $this->assertAuthenticated('platform');
        $this->assertGuest('web');
        $this->get('/platform')->assertOk();
    }

    public function test_agency_login_requires_an_explicit_agency_selector(): void
    {
        $this->post('/login', ['email' => 'existing@example.test', 'password' => 'ExistingPassword123!'])->assertSessionHasErrors('agency_code');
        $this->assertGuest('web');
    }

    public function test_console_requires_explicit_action_blocks_grants_and_revokes_only_the_selected_flag(): void
    {
        $before = (array) DB::table('User')->where('id', 'existing-user')->first();
        $this->artisan('platform-owner:access', ['user' => 'existing-user'])->assertFailed();
        $this->artisan('platform-owner:access', ['user' => 'existing-user', '--grant' => true, '--revoke' => true])->assertFailed();
        $this->artisan('platform-owner:access', ['user' => 'existing-user', '--grant' => true])
            ->expectsOutputToContain('grants are disabled')->assertFailed();
        $this->assertSame($before, (array) DB::table('User')->where('id', 'existing-user')->first());
        $this->assertDatabaseCount('platform_access_audits', 0);
        DB::table('User')->where('id', 'existing-user')->update(['is_platform_owner' => true]);
        $this->artisan('platform-owner:access', ['user' => 'existing-user', '--revoke' => true])->assertSuccessful();
        $this->assertSame($before, (array) DB::table('User')->where('id', 'existing-user')->first());
    }

    public function test_service_rejects_promotion_even_for_a_trusted_console_actor_and_an_existing_session(): void
    {
        $user = User::query()->findOrFail('existing-user');
        $before = (array) DB::table('User')->where('id', $user->id)->first();
        $this->actingAs($user, 'platform')->get('/platform')->assertForbidden();
        try {
            app(PlatformOwnerAccessService::class)->changeAccess($user->id, true, 'independently-verified:claim');
            $this->fail('No actor string may enable promotion.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('grants are disabled', $exception->errors()['user'][0]);
        }
        $this->assertSame($before, (array) DB::table('User')->where('id', $user->id)->first());
        $this->assertDatabaseCount('platform_access_audits', 0);
        $this->get('/platform')->assertForbidden();
    }

    public function test_console_cannot_create_a_user_or_grant_access_to_an_inactive_user(): void
    {
        $this->artisan('platform-owner:access', ['user' => 'missing-user', '--revoke' => true])->assertFailed();
        $this->assertDatabaseCount('User', 1);
        DB::table('User')->where('id', 'existing-user')->update(['active' => false]);
        $this->artisan('platform-owner:access', ['user' => 'existing-user', '--grant' => true])->assertFailed();
        $this->assertFalse(User::query()->findOrFail('existing-user')->is_platform_owner);
    }

    public function test_missing_migration_fails_closed_and_console_does_not_apply_it(): void
    {
        Schema::table('User', function (Blueprint $table): void {
            $table->dropColumn('is_platform_owner');
        });
        $this->actingAs(User::query()->findOrFail('existing-user'), 'platform')->get('/platform')->assertForbidden();
        $this->artisan('platform-owner:access', ['user' => 'existing-user', '--grant' => true])->assertFailed();
        $this->assertFalse(Schema::hasColumn('User', 'is_platform_owner'));
    }

    public function test_console_revocations_and_repeated_revocations_record_safe_accurate_audits(): void
    {
        DB::table('User')->where('id', 'existing-user')->update(['is_platform_owner' => true, 'accountBookId' => null]);
        $this->actingAs(User::query()->findOrFail('existing-user'), 'platform')->get('/platform')->assertOk();
        $this->artisan('platform-owner:access', ['user' => 'existing-user', '--revoke' => true])->assertSuccessful();
        $this->assertDatabaseHas('platform_access_audits', ['target_user_id' => 'existing-user', 'previous_value' => true,
            'new_value' => false, 'action' => 'revoke', 'source' => 'console:platform-owner:access', 'actor_user_id' => null]);
        $audit = DB::table('platform_access_audits')->first();
        $this->assertNotEmpty($audit->actor_identity);
        $this->assertNotEmpty($audit->created_at);
        $this->assertNotEmpty($audit->id);
        $this->assertEqualsCanonicalizing(['id', 'target_user_id', 'previous_value', 'new_value', 'action', 'source', 'actor_user_id', 'actor_identity', 'created_at'], array_keys((array) $audit));
        $this->get('/platform')->assertForbidden();
        $this->artisan('platform-owner:access', ['user' => 'existing-user', '--revoke' => true])->assertSuccessful();
        $this->assertDatabaseHas('platform_access_audits', ['previous_value' => false, 'new_value' => false, 'action' => 'revoke']);
        $this->assertDatabaseCount('platform_access_audits', 2);
    }

    public function test_audit_insert_failure_rolls_back_a_revocation_and_preserves_existing_access(): void
    {
        DB::table('User')->where('id', 'existing-user')->update(['is_platform_owner' => true, 'accountBookId' => null]);
        $before = (array) DB::table('User')->where('id', 'existing-user')->first();
        $this->actingAs(User::query()->findOrFail('existing-user'), 'platform');
        DB::unprepared("CREATE TRIGGER reject_platform_audit BEFORE INSERT ON platform_access_audits BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END;");
        $this->artisan('platform-owner:access', ['user' => 'existing-user', '--revoke' => true])->assertFailed();
        $this->assertSame($before, (array) DB::table('User')->where('id', 'existing-user')->first());
        $this->assertDatabaseCount('platform_access_audits', 0);
        $this->get('/platform')->assertOk();
    }

    public function test_console_requires_audit_storage_before_changing_privileges(): void
    {
        Schema::drop('platform_access_audits');
        $this->artisan('platform-owner:access', ['user' => 'existing-user', '--grant' => true])->assertFailed();
        $this->assertFalse(User::query()->findOrFail('existing-user')->is_platform_owner);
    }

    public function test_identity_locks_cannot_be_requested_outside_a_transaction(): void
    {
        $this->expectException(LogicException::class);
        app(UserIdentityProtection::class)->lockUser('existing-user');
    }

    public function test_migration_cannot_drop_platform_authorization_data_on_rollback(): void
    {
        $this->expectException(LogicException::class);
        (require database_path('migrations/2026_11_08_072633_add_is_platform_owner_to_user_table.php'))->down();
    }
}
