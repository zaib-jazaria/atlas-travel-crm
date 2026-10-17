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

class PasswordRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('User', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('email')->unique();
            $table->string('name');
            $table->string('passwordHash');
            $table->string('role')->default('OWNER');
            $table->string('accountBookId')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('createdAt')->nullable();
            $table->timestamp('updatedAt')->nullable();
        });
        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        DB::table('User')->insert([
            'id' => 'recovery-user',
            'email' => 'owner@example.test',
            'name' => 'Atlas Owner',
            'passwordHash' => Hash::make('OldPassword2026'),
            'role' => 'OWNER',
            'active' => true,
        ]);
    }

    public function test_recovery_page_uses_work_email_as_username_and_sends_reset_notification(): void
    {
        Notification::fake();

        $this->get('/forgot-password')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/ForgotPassword'));

        $this->from('/forgot-password')->post('/forgot-password', ['email' => ' OWNER@EXAMPLE.TEST '])
            ->assertRedirect('/forgot-password')
            ->assertSessionHas('status');

        Notification::assertSentTo(User::query()->findOrFail('recovery-user'), ResetPassword::class);
    }

    public function test_user_can_set_a_new_password_with_a_valid_reset_token(): void
    {
        Notification::fake();
        $user = User::query()->findOrFail('recovery-user');
        $this->post('/forgot-password', ['email' => $user->email]);

        $token = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;
            return true;
        });
        $this->assertIsString($token);

        $this->post('/password/reset', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'NewStrongPassword2026',
            'password_confirmation' => 'NewStrongPassword2026',
        ])->assertRedirect('/login')->assertSessionHas('success');

        $this->assertTrue(Hash::check('NewStrongPassword2026', (string) DB::table('User')->where('id', $user->id)->value('passwordHash')));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }
}
