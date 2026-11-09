<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use Tests\TwoAgencyFixture;

class PasswordRecoveryTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $fixture = TwoAgencyFixture::create(true, true);
        $this->user = $fixture->user('user-a');
        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
        Notification::fake();
    }

    public function test_agency_recovery_requires_the_agency_code_and_sends_a_reset_link(): void
    {
        $this->get('/forgot-password')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Auth/ForgotPassword')->where('platform', false));
        $this->post('/forgot-password', ['email' => $this->user->email])->assertSessionHasErrors('agency_code');
        Notification::assertNothingSent();
        $this->post('/forgot-password', ['agency_code' => 'AGENCY-A', 'email' => strtoupper($this->user->email)])->assertSessionHas('status');
        Notification::assertSentTo($this->user, ResetPassword::class);
    }

    public function test_legacy_email_only_tokens_cannot_reset_an_agency_password(): void
    {
        $token = 'legacy-token-from-before-the-identity-cutover';
        DB::table('password_reset_tokens')->insert(['email' => $this->user->email, 'token' => Hash::make($token), 'created_at' => now()]);
        $before = $this->user->passwordHash;
        $this->post('/password/reset', ['agency_code' => 'AGENCY-A', 'email' => $this->user->email, 'token' => $token,
            'password' => 'NewStrongPassword2026', 'password_confirmation' => 'NewStrongPassword2026'])->assertSessionHasErrors('email');
        $this->assertSame($before, $this->user->fresh()->passwordHash);
    }
}
