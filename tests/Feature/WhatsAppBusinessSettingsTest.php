<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class WhatsAppBusinessSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true]);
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
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        Schema::create('AtlasCompanyMembership', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('userId');
            $table->string('accountBookId');
            $table->string('role');
            $table->boolean('active');
        });
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->text('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
        });
        Schema::create('WhatsAppNumberMapping', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('phoneNumberId');
            $table->string('displayPhoneNumber');
            $table->string('assignedStaffId')->nullable();
            $table->string('targetPackageName')->nullable();
            $table->boolean('isActive')->default(true);
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        $migration = require base_path('database/migrations/2026_10_28_080020_create_whatsapp_business_integrations_table.php');
        $migration->up();
        $messageStatusMigration = require base_path('database/migrations/2026_10_31_000001_create_whatsapp_test_message_statuses_table.php');
        $messageStatusMigration->up();

        DB::table('AccountBook')->insert(['id' => 'company-a', 'name' => 'Atlas', 'code' => 'AT', 'baseCurrency' => 'MYR', 'active' => true]);
        DB::table('User')->insert([
            ['id' => 'owner-a', 'email' => 'owner@example.test', 'name' => 'Owner', 'passwordHash' => bcrypt('password'), 'role' => 'OWNER', 'accountBookId' => 'company-a', 'active' => true],
            ['id' => 'clerk-a', 'email' => 'clerk@example.test', 'name' => 'Clerk', 'passwordHash' => bcrypt('password'), 'role' => 'CLERK', 'accountBookId' => 'company-a', 'active' => true],
        ]);
    }

    public function test_admin_can_verify_and_save_company_credentials_encrypted_with_provider_numbers(): void
    {
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/v22.0/123456789/phone_numbers*' => Http::response(['data' => [[
            'id' => '9876543210', 'display_phone_number' => '+60123456789', 'verified_name' => 'Atlas Travel',
            'quality_rating' => 'GREEN', 'code_verification_status' => 'VERIFIED',
        ]]], 200)]);
        $token = 'EAAG'.str_repeat('a', 48);

        $this->actingAs(User::query()->findOrFail('owner-a'))->post('/settings/whatsapp-business/connect', [
            'businessAccountId' => '123456789', 'accessToken' => $token, 'graphVersion' => 'v22.0',
        ])->assertRedirect()->assertSessionHas('success');

        $stored = DB::table('WhatsAppBusinessIntegration')->where('accountBookId', 'company-a')->first();
        $this->assertNotSame($token, $stored->accessToken);
        $this->assertSame($token, Crypt::decryptString($stored->accessToken));
        $this->assertTrue((bool) $stored->connected);
        $this->assertSame('9876543210', json_decode($stored->phoneNumbers, true)[0]['id']);
        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/v22.0/123456789/phone_numbers?')
            && $request->hasHeader('Authorization', 'Bearer '.$token));
    }

    public function test_failed_meta_verification_does_not_save_credentials(): void
    {
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/v22.0/*' => Http::response(['error' => ['message' => 'Invalid access token']], 401)]);

        $this->actingAs(User::query()->findOrFail('owner-a'))->postJson('/settings/whatsapp-business/connect', [
            'businessAccountId' => '123456789', 'accessToken' => 'EAAG'.str_repeat('b', 48), 'graphVersion' => 'v22.0',
        ])->assertUnprocessable()->assertJsonValidationErrors('connection');

        $this->assertSame(0, DB::table('WhatsAppBusinessIntegration')->count());
    }

    public function test_business_configuration_page_never_exposes_saved_access_token(): void
    {
        $token = 'EAAG'.str_repeat('c', 48);
        DB::table('WhatsAppBusinessIntegration')->insert([
            'id' => 'integration-a', 'accountBookId' => 'company-a', 'businessAccountId' => '123456789',
            'accessToken' => Crypt::encryptString($token), 'graphVersion' => 'v22.0', 'phoneNumbers' => '[]',
            'connected' => true, 'verifiedAt' => now(), 'createdAt' => now(), 'updatedAt' => now(),
        ]);

        $this->actingAs(User::query()->findOrFail('owner-a'))->get('/settings/whatsapp-business')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Settings/WhatsAppBusiness')
                ->where('integration.hasAccessToken', true)
                ->missing('integration.accessToken')
                ->missing('integration.token'));
    }

    public function test_only_owner_and_admin_can_manage_business_api_credentials(): void
    {
        Http::preventStrayRequests();

        $this->actingAs(User::query()->findOrFail('clerk-a'))->get('/settings/whatsapp-business')->assertForbidden();
        $this->actingAs(User::query()->findOrFail('clerk-a'))->post('/settings/whatsapp-business/connect', [])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_owner_can_add_a_meta_verified_sender_number_to_company_routing(): void
    {
        $this->actingAs(User::query()->findOrFail('owner-a'))->withoutVite();
        DB::table('WhatsAppBusinessIntegration')->insert([
            'id' => 'integration-a', 'accountBookId' => 'company-a', 'businessAccountId' => '123456789',
            'accessToken' => Crypt::encryptString('EAAG'.str_repeat('e', 48)), 'graphVersion' => 'v22.0',
            'phoneNumbers' => json_encode([['id' => '9876543210', 'displayPhoneNumber' => '+60123456789']]),
            'connected' => true, 'verifiedAt' => now(), 'createdAt' => now(), 'updatedAt' => now(),
        ]);

        $this->post('/settings/whatsapp-business/sender-lines', [
            'phoneNumberId' => '9876543210', 'assignedStaffId' => '', 'targetPackageName' => '',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('WhatsAppNumberMapping', [
            'accountBookId' => 'company-a', 'phoneNumberId' => '9876543210', 'displayPhoneNumber' => '+60123456789',
        ]);
    }

    public function test_admin_can_send_a_template_test_to_one_selected_recipient(): void
    {
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/v22.0/9876543210/messages' => Http::response(['messages' => [['id' => 'wamid.test-001']]], 200)]);
        DB::table('WhatsAppBusinessIntegration')->insert([
            'id' => 'integration-a', 'accountBookId' => 'company-a', 'businessAccountId' => '123456789',
            'accessToken' => Crypt::encryptString('EAAG'.str_repeat('d', 48)), 'graphVersion' => 'v22.0',
            'phoneNumbers' => json_encode([['id' => '9876543210', 'displayPhoneNumber' => '+60123456789']]),
            'connected' => true, 'verifiedAt' => now(), 'createdAt' => now(), 'updatedAt' => now(),
        ]);

        $this->actingAs(User::query()->findOrFail('owner-a'))->post('/settings/whatsapp-business/test-message', [
            'phoneNumberId' => '9876543210', 'recipientPhone' => '+60112223333',
            'templateName' => 'hello_world', 'templateLanguage' => 'en_US',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('WhatsAppTestMessageStatus', [
            'accountBookId' => 'company-a', 'phoneNumberId' => '9876543210',
            'recipientPhone' => '60112223333', 'templateName' => 'hello_world',
            'templateLanguage' => 'en_US', 'providerMessageId' => 'wamid.test-001', 'status' => 'ACCEPTED',
        ]);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://graph.facebook.com/v22.0/9876543210/messages'
            && $request['to'] === '60112223333' && $request['type'] === 'template'
            && $request['template']['name'] === 'hello_world' && $request['template']['language']['code'] === 'en_US');
    }
}
