<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PlatformOwnerSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\TwoAgencyFixture;

class PlatformOwnerBootstrapTest extends TestCase
{
    private const PASSWORD = 'TestOnlyPassword123!';

    protected function setUp(): void
    {
        parent::setUp();
        TwoAgencyFixture::create(true, true);
        Schema::create('platform_access_audits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('target_user_id')->references('id')->on('User')->restrictOnDelete();
            $table->boolean('previous_value');
            $table->boolean('new_value');
            $table->string('action', 16);
            $table->string('source', 80);
            $table->text('actor_user_id')->nullable();
            $table->string('actor_identity', 255);
            $table->timestampTz('created_at');
        });
    }

    private function bootstrap(string $email = 'owner@example.test', string $confirmation = self::PASSWORD): PendingCommand
    {
        return $this->artisan('platform-owner:bootstrap', ['--database' => ':memory:'])
            ->expectsQuestion('Platform Owner name', 'Platform Operator')
            ->expectsQuestion('Platform Owner email', $email)
            ->expectsQuestion('Platform Owner password (15–72 bytes)', self::PASSWORD)
            ->expectsQuestion('Confirm password', $confirmation);
    }

    private function seedOwner(string $email, string $password = self::PASSWORD): void
    {
        config(['atlas.platform_owner' => [
            'database' => ':memory:',
            'name' => 'Platform Operator',
            'email' => $email,
            'password' => $password,
        ]]);
        $this->seed(PlatformOwnerSeeder::class);
    }

    public function test_seeding_preserves_an_owner_created_by_console(): void
    {
        $this->bootstrap()->assertSuccessful();
        $this->seedOwner('owner@example.test', 'DifferentTestPassword123!');

        $owner = User::query()->whereNull('accountBookId')->sole();
        $this->assertTrue(Hash::check(self::PASSWORD, $owner->passwordHash));
        $this->assertDatabaseCount('platform_access_audits', 1);
    }

    public function test_production_seeding_rejects_sqlite_before_writing_any_data(): void
    {
        $this->app['env'] = 'production';
        config(['atlas.platform_owner.database' => ':memory:']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('explicitly named PostgreSQL database');
        $this->artisan('db:seed', ['--force' => true, '--no-interaction' => true])->run();
    }

    public function test_seeder_creates_one_central_identity_and_repeat_does_not_reset_it(): void
    {
        $agencies = DB::table('AccountBook')->count();
        $memberships = DB::table('AtlasCompanyMembership')->count();
        $this->seedOwner(' OWNER@example.test ');
        $owner = User::query()->whereNull('accountBookId')->sole();
        $this->seedOwner('owner@example.test', 'DifferentTestPassword123!');
        $this->assertTrue($owner->isPlatformOwner());
        $this->assertSame('owner@example.test', $owner->email);
        $this->assertTrue(Hash::check(self::PASSWORD, $owner->passwordHash));
        $this->assertSame($owner->passwordHash, $owner->fresh()->passwordHash);
        $this->assertNull($owner->role_id);
        $this->assertFalse($owner->memberships()->exists());
        $this->assertDatabaseCount('AccountBook', $agencies);
        $this->assertDatabaseCount('AtlasCompanyMembership', $memberships);
        $this->assertDatabaseCount('platform_access_audits', 1);
        $this->assertDatabaseHas('platform_access_audits', ['target_user_id' => $owner->id, 'source' => 'seeder:PlatformOwnerSeeder', 'action' => 'bootstrap']);
    }

    public function test_seeder_refuses_an_existing_agency_email(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('This email is already used by an agency identity.');
        try {
            $this->seedOwner(' USER-A@example.test ');
        } finally {
            $this->assertDatabaseCount('platform_access_audits', 0);
            $this->assertFalse(User::query()->whereNull('accountBookId')->exists());
        }
    }

    public function test_command_bootstraps_central_login_without_granting_agency_access(): void
    {
        $this->bootstrap()->assertSuccessful();
        $owner = User::query()->whereNull('accountBookId')->sole();
        $this->assertNull($owner->role_id);
        $this->assertFalse($owner->memberships()->exists());
        $this->assertDatabaseHas('platform_access_audits', [
            'target_user_id' => $owner->id, 'previous_value' => false, 'new_value' => true,
            'action' => 'bootstrap', 'source' => 'console:platform-owner:bootstrap', 'actor_user_id' => null,
        ]);
        $this->post('/platform/login', ['email' => $owner->email, 'password' => self::PASSWORD])->assertRedirect('/platform');
        $this->assertAuthenticatedAs($owner, 'platform');
        $this->assertGuest('web');
        $this->get('/platform')->assertOk();
        $this->post('/login', ['agency_code' => 'AGENCY-A', 'email' => $owner->email, 'password' => self::PASSWORD])
            ->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_agency_login_and_access_still_work_but_central_login_and_promotion_are_denied(): void
    {
        $this->bootstrap()->assertSuccessful();
        $credentials = ['email' => 'user-a@example.test', 'password' => 'FixturePassword123!'];
        $this->post('/platform/login', $credentials)->assertSessionHasErrors('email');
        $this->assertGuest('platform');
        $this->post('/login', [...$credentials, 'agency_code' => 'AGENCY-A'])->assertRedirect('/dashboard');
        $this->get('/profile')->assertOk();
        $agencyUser = User::query()->where('email', $credentials['email'])->sole();
        $this->artisan('platform-owner:access', ['user' => $agencyUser->id, '--grant' => true])->assertFailed();
        $this->assertFalse($agencyUser->fresh()->is_platform_owner);
        $this->assertDatabaseCount('platform_access_audits', 1);
    }

    public function test_command_rejects_agency_collision_password_mismatch_and_wrong_database(): void
    {
        $this->bootstrap('USER-A@example.test')->expectsOutput('This email is already used by an agency identity.')->assertFailed();
        $this->bootstrap(confirmation: 'OtherTestPassword123!')->expectsOutput('The passwords do not match.')->assertFailed();
        $this->artisan('platform-owner:bootstrap', ['--database' => 'wrong-database'])->assertFailed();
        $this->assertFalse(User::query()->whereNull('accountBookId')->exists());
        $this->assertDatabaseCount('platform_access_audits', 0);
    }

    public function test_command_rejects_duplicate_bootstrap_even_after_owner_is_revoked(): void
    {
        $this->bootstrap()->assertSuccessful();
        $owner = User::query()->whereNull('accountBookId')->sole();
        $this->bootstrap()->assertFailed();
        $this->bootstrap('different@example.test')->assertFailed();
        $this->assertSame($owner->passwordHash, $owner->fresh()->passwordHash);
        DB::table('User')->where('id', $owner->id)->update(['is_platform_owner' => false]);
        $this->bootstrap('different@example.test')->assertFailed();
        $this->assertSame(1, User::query()->whereNull('accountBookId')->count());
        $this->assertDatabaseCount('platform_access_audits', 1);
    }

    public function test_audit_write_failure_rolls_back_creation(): void
    {
        DB::unprepared("CREATE TRIGGER reject_bootstrap_audit BEFORE INSERT ON platform_access_audits BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END;");
        $this->bootstrap()->assertFailed();

        $this->assertFalse(User::query()->whereNull('accountBookId')->exists());
        $this->assertDatabaseCount('platform_access_audits', 0);
    }
}
