<?php

namespace Tests\Feature;

use App\Mail\UserAccessRequested;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\AgencyIdentity;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use Tests\TwoAgencyFixture;

class AgencyIdentityTest extends TestCase
{
    private const EMAIL = 'admin@example.com';

    private const PASSWORD_A = 'AgencyAPassword123!';

    private const PASSWORD_B = 'AgencyBPassword456!';

    private TwoAgencyFixture $agencies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agencies = TwoAgencyFixture::create(true, true);
        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        foreach (['a' => self::PASSWORD_A, 'b' => self::PASSWORD_B] as $suffix => $password) {
            $this->agencies->user('user-'.$suffix)->forceFill(['email' => self::EMAIL, 'passwordHash' => Hash::make($password)])->save();
        }
        Mail::fake();
        Notification::fake();
    }

    private function signIn(string $agency, string $password): TestResponse
    {
        return $this->post('/login', ['agency_code' => $agency, 'email' => self::EMAIL, 'password' => $password]);
    }

    private function resetToken(User $user, string $suffix): string
    {
        $this->post('/forgot-password', ['agency_code' => 'AGENCY-'.strtoupper($suffix), 'email' => $user->email])->assertSessionHas('status');
        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token, $user, $suffix): bool {
            $token = $notification->token;
            $url = $notification->toMail($user)->actionUrl;
            $this->assertStringContainsString('agency_code=AGENCY-'.strtoupper($suffix), $url);
            $this->assertStringContainsString('admin%40example.com', $url);

            return true;
        });
        $this->assertIsString($token);

        return $token;
    }

    private function platformUser(): User
    {
        return User::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Central operator', 'email' => self::EMAIL,
            'passwordHash' => Hash::make('PlatformPassword123!'), 'role' => 'VIEWER', 'active' => true, 'is_platform_owner' => true, 'accountBookId' => null]);
    }

    public function test_same_email_has_distinct_passwords_profiles_and_roles(): void
    {
        $this->signIn(' agency-a ', self::PASSWORD_A)->assertRedirect('/dashboard')->assertSessionHas('atlas_account_book_id', $this->agencies->id('agency-a'));
        $this->assertAuthenticatedAs($this->agencies->user('user-a'), 'web');
        $this->get('/profile')->assertOk()->assertInertia(fn (Assert $page) => $page->where('profile.name', 'user-a')->where('profile.email', self::EMAIL));
        $this->assertTrue($this->agencies->user('user-a')->hasPermission('users.users.manage', $this->agencies->id('agency-a')));
        $this->post('/company/switch', ['company_id' => $this->agencies->id('agency-b')])->assertForbidden();
        $this->post('/logout')->assertRedirect('/login');
        $this->signIn('AGENCY-B', self::PASSWORD_B)->assertRedirect('/dashboard')->assertSessionHas('atlas_account_book_id', $this->agencies->id('agency-b'));
        $this->assertAuthenticatedAs($this->agencies->user('user-b'), 'web');
        $this->get('/profile')->assertOk()->assertInertia(fn (Assert $page) => $page->where('profile.name', 'user-b')->where('profile.email', self::EMAIL));
        $this->assertFalse($this->agencies->user('user-b')->hasPermission('users.users.manage', $this->agencies->id('agency-b')));
        $this->assertTrue($this->agencies->user('user-b')->hasPermission('travel.packages.view', $this->agencies->id('agency-b')));
    }

    public function test_existing_zafirah_identity_can_sign_in_without_rewriting_its_legacy_hash(): void
    {
        $user = $this->agencies->user('user-a');
        $legacyHash = '$2a$'.substr(Hash::make(self::PASSWORD_A), 4);
        DB::table('AccountBook')->where('id', $user->accountBookId)->update(['code' => 'ATLASLOCAL']);
        $user->forceFill(['email' => strtoupper(self::EMAIL), 'passwordHash' => $legacyHash])->save();
        $this->signIn('ATLASLOCAL', self::PASSWORD_A)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame($legacyHash, $user->fresh()->passwordHash);
        $this->assertSame(strtoupper(self::EMAIL), $user->fresh()->email);
    }

    public function test_login_requires_explicit_agency_and_does_not_accept_other_agency_password(): void
    {
        $this->post('/login', ['email' => self::EMAIL, 'password' => self::PASSWORD_A])->assertSessionHasErrors('agency_code');
        $this->signIn('AGENCY-A', self::PASSWORD_B)->assertSessionHasErrors('email');
        $this->signIn('AGENCY-B', self::PASSWORD_A)->assertSessionHasErrors('email');
        $this->signIn('UNKNOWN', self::PASSWORD_A)->assertSessionHasErrors('email');
        $this->assertGuest('web');
        $this->assertNull(Auth::guard('web')->getProvider()->retrieveByCredentials(['email' => self::EMAIL]));
    }

    public function test_login_rejects_inactive_membership_and_inactive_agency(): void
    {
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-a'))->update(['active' => false]);
        $this->signIn('AGENCY-A', self::PASSWORD_A)->assertSessionHasErrors('email');
        DB::table('AccountBook')->where('id', $this->agencies->id('agency-b'))->update(['active' => false]);
        $this->signIn('AGENCY-B', self::PASSWORD_B)->assertSessionHasErrors('email');
        $this->assertGuest('web');
    }

    public function test_reset_tokens_are_independent_and_one_time_for_identical_emails(): void
    {
        $a = $this->agencies->user('user-a');
        $b = $this->agencies->user('user-b');
        $tokenA = $this->resetToken($a, 'a');
        $tokenB = $this->resetToken($b, 'b');
        $this->assertNotSame($tokenA, $tokenB);
        $this->assertDatabaseCount('password_reset_tokens', 2);
        $data = ['email' => self::EMAIL, 'token' => $tokenA, 'password' => 'NewAgencyPassword123!', 'password_confirmation' => 'NewAgencyPassword123!'];
        $this->post('/password/reset', [...$data, 'agency_code' => 'AGENCY-B'])->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check(self::PASSWORD_B, $b->fresh()->passwordHash));
        $this->post('/password/reset', [...$data, 'agency_code' => 'AGENCY-A'])->assertRedirect('/login')->assertSessionHas('success');
        $this->assertTrue(Hash::check('NewAgencyPassword123!', $a->fresh()->passwordHash));
        $this->assertTrue(Hash::check(self::PASSWORD_B, $b->fresh()->passwordHash));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $a->getEmailForPasswordReset()]);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $b->getEmailForPasswordReset()]);
        $this->post('/password/reset', [...$data, 'agency_code' => 'AGENCY-A'])->assertSessionHasErrors('email');
        $this->travel(61)->seconds();
        $this->post('/password/reset', [...$data, 'token' => $tokenB, 'agency_code' => 'AGENCY-B'])->assertRedirect('/login')->assertSessionHas('success');
    }

    public function test_email_change_invalidates_an_existing_reset_token(): void
    {
        $user = $this->agencies->user('user-a');
        $token = $this->resetToken($user, 'a');
        $user->forceFill(['email' => 'replacement@example.test'])->save();
        $this->post('/password/reset', ['agency_code' => 'AGENCY-A', 'email' => $user->email, 'token' => $token,
            'password' => 'NewAgencyPassword123!', 'password_confirmation' => 'NewAgencyPassword123!'])->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check(self::PASSWORD_A, $user->fresh()->passwordHash));
    }

    public function test_platform_identity_can_share_email_but_never_share_an_agency_session(): void
    {
        $central = $this->platformUser();
        $this->post('/platform/login', ['email' => self::EMAIL, 'password' => self::PASSWORD_A])->assertSessionHasErrors('email');
        $this->signIn('AGENCY-A', 'PlatformPassword123!')->assertSessionHasErrors('email');
        $this->post('/platform/login', ['email' => self::EMAIL, 'password' => 'PlatformPassword123!'])->assertRedirect('/platform');
        $this->assertAuthenticatedAs($central, 'platform');
        $this->assertGuest('web');
        $this->get('/platform')->assertOk()->assertInertia(fn (Assert $page) => $page->where('operator.name', 'Central operator'));
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertNull(Auth::guard('web')->getProvider()->retrieveById($central->id));
        $this->assertNull(Auth::guard('platform')->getProvider()->retrieveById($this->agencies->id('user-a')));
        $this->post('/platform/logout')->assertRedirect('/platform/login');
        $this->assertGuest('platform');
    }

    public function test_platform_reset_is_separate_from_agency_reset(): void
    {
        $central = $this->platformUser();
        $agency = $this->agencies->user('user-a');
        $agencyToken = $this->resetToken($agency, 'a');
        $this->post('/platform/forgot-password', ['email' => self::EMAIL])->assertSessionHas('status');
        $centralToken = null;
        Notification::assertSentTo($central, ResetPassword::class, function (ResetPassword $notification) use (&$centralToken, $central): bool {
            $centralToken = $notification->token;
            $this->assertStringContainsString('/platform/password/reset/', $notification->toMail($central)->actionUrl);

            return true;
        });
        $data = ['email' => self::EMAIL, 'password' => 'NewCentralPassword123!', 'password_confirmation' => 'NewCentralPassword123!'];
        $this->post('/platform/password/reset', [...$data, 'token' => $agencyToken])->assertSessionHasErrors('email');
        $this->post('/password/reset', [...$data, 'token' => $centralToken, 'agency_code' => 'AGENCY-A'])->assertSessionHasErrors('email');
        $this->post('/platform/password/reset', [...$data, 'token' => $centralToken])->assertRedirect('/platform/login');
        $this->assertTrue(Hash::check('NewCentralPassword123!', $central->fresh()->passwordHash));
        $this->assertTrue(Hash::check(self::PASSWORD_A, $agency->fresh()->passwordHash));
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $agency->getEmailForPasswordReset()]);
    }

    public function test_agency_invites_create_and_activate_distinct_accounts_with_the_same_email(): void
    {
        $email = 'invited@example.test';
        $users = [];
        $tokens = [];
        foreach (['a', 'b'] as $suffix) {
            $companyId = $this->agencies->id('agency-'.$suffix);
            $roleId = Role::query()->where('accountBookId', $companyId)->where('name', 'ADMIN')->sole()->id;
            DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-'.$suffix))->update(['role_id' => $roleId]);
            $employeeId = (string) Str::uuid();
            DB::table('AtlasEmployee')->insert(['id' => $employeeId, 'accountBookId' => $companyId, 'employeeNo' => 'INVITE', 'fullName' => 'Invite '.$suffix,
                'email' => $email, 'employmentStatus' => 'ACTIVE', 'createdAt' => now(), 'updatedAt' => now()]);
            $this->actingAs($this->agencies->user('user-'.$suffix), 'web')->withSession(['atlas_account_book_id' => $companyId]);
            $this->post('/users/users', ['employee_id' => $employeeId, 'role_id' => $roleId])->assertSessionHasNoErrors()->assertRedirect('/users/users');
            $users[$suffix] = User::query()->where('accountBookId', $companyId)->where('email', $email)->sole();
            $this->assertFalse($users[$suffix]->active);
            Mail::assertSent(UserAccessRequested::class, function ($mail) use ($suffix, &$tokens): bool {
                if ($mail->agencyCode !== 'AGENCY-'.strtoupper($suffix)) {
                    return false;
                }
                $tokens[$suffix] = basename($mail->setupUrl);

                return true;
            });
        }
        $this->assertNotSame($users['a']->id, $users['b']->id);
        $beforeB = $users['b']->passwordHash;
        $this->get('/account/setup/'.$tokens['a'])->assertOk()->assertInertia(fn (Assert $page) => $page->where('recipient.agencyCode', 'AGENCY-A'));
        $this->post('/account/setup/'.$tokens['a'], ['password' => 'InvitedAgencyA123!', 'password_confirmation' => 'InvitedAgencyA123!', 'agency_code' => 'AGENCY-B'])->assertRedirect('/login');
        $this->assertTrue($users['a']->fresh()->active);
        $this->assertFalse($users['b']->fresh()->active);
        $this->assertSame($beforeB, $users['b']->fresh()->passwordHash);
        $this->assertDatabaseHas('AtlasUserInvitation', ['userId' => $users['b']->id, 'acceptedAt' => null]);
        $this->post('/account/setup/'.$tokens['b'], ['password' => 'InvitedAgencyB456!', 'password_confirmation' => 'InvitedAgencyB456!'])->assertRedirect('/login');
        $this->assertTrue(Hash::check('InvitedAgencyA123!', $users['a']->fresh()->passwordHash));
        $this->assertTrue(Hash::check('InvitedAgencyB456!', $users['b']->fresh()->passwordHash));
    }

    public function test_agency_admin_cannot_edit_or_disable_same_email_account_in_another_agency(): void
    {
        $a = $this->agencies->user('user-a');
        $b = $this->agencies->user('user-b');
        $roleId = Role::query()->where('accountBookId', $a->accountBookId)->where('name', 'ADMIN')->sole()->id;
        $this->actingAs($this->agencies->user('shared-user'), 'web')->withSession(['atlas_account_book_id' => $a->accountBookId]);
        $this->put('/users/users/'.$b->id, ['name' => 'Hijacked', 'email' => self::EMAIL, 'role_id' => $roleId, 'active' => false])->assertNotFound();
        $this->put('/users/users/'.$a->id, ['name' => 'Agency A renamed', 'email' => self::EMAIL, 'role_id' => $roleId, 'active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($a->fresh()->active);
        $this->assertSame('Agency A renamed', $a->fresh()->name);
        $this->assertTrue($b->fresh()->active);
        $this->assertSame('user-b', $b->fresh()->name);
        $this->assertTrue(Hash::check(self::PASSWORD_B, $b->fresh()->passwordHash));
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => $this->agencies->id('membership-b'), 'active' => true]);
        $this->post('/logout');
        $this->signIn('AGENCY-A', self::PASSWORD_A)->assertSessionHasErrors('email');
        $this->signIn('AGENCY-B', self::PASSWORD_B)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($b, 'web');
    }

    public function test_database_rejects_normalized_duplicate_email_in_one_agency(): void
    {
        $this->expectException(QueryException::class);
        $user = (array) DB::table('User')->where('id', $this->agencies->id('user-a'))->first();
        DB::table('User')->insert([...$user, 'id' => (string) Str::uuid(), 'email' => ' ADMIN@EXAMPLE.COM ']);
    }

    public function test_database_rejects_membership_for_another_agencys_identity(): void
    {
        $this->expectException(QueryException::class);
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-b'))->update(['userId' => $this->agencies->id('user-a')]);
    }

    public function test_migration_preflight_preserves_independent_user_ids_and_password_hashes(): void
    {
        $before = DB::table('User')->orderBy('id')->get()->toJson();
        DB::transaction(fn () => app(AgencyIdentity::class)->assertLegacyCompatible());
        $this->assertSame($before, DB::table('User')->orderBy('id')->get()->toJson());
    }
}
