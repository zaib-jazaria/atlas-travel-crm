<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    public function test_meta_verification_query_parameters_are_accepted(): void
    {
        config()->set('atlas.whatsapp.verify_token', 'test-verify-token');

        $this->get('/api/v1/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=test-verify-token&hub.challenge=verified')
            ->assertOk()->assertSeeText('verified');
    }

    public function test_signature_routing_and_replay_protection(): void
    {
        $this->seedData();
        config()->set('atlas.whatsapp.app_secret', 'test-secret');
        $payload = json_encode(['object' => 'whatsapp_business_account', 'entry' => [[
            'changes' => [['value' => ['metadata' => ['phone_number_id' => '123456'],
                'contacts' => [['wa_id' => '60123456789', 'profile' => ['name' => 'Amina']]],
                'messages' => [['id' => 'wamid.001', 'from' => '60123456789', 'type' => 'text',
                    'text' => ['body' => 'Korea package please']]]]]],
        ]]], JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $payload, 'test-secret');
        $this->call('POST', '/api/v1/whatsapp/webhook', [], [], [],
            ['HTTP_X_HUB_SIGNATURE_256' => $signature, 'CONTENT_TYPE' => 'application/json'], $payload)
            ->assertOk()->assertJsonPath('processed', 1);
        $this->assertSame('staff', DB::table('TravelEnquiry')->value('assignedToUserId'));
        $this->assertSame('Korea', DB::table('TravelEnquiry')->value('requestedDestination'));
        $this->assertSame(1, DB::table('TravelCommunicationLog')->count());
        $this->call('POST', '/api/v1/whatsapp/webhook', [], [], [],
            ['HTTP_X_HUB_SIGNATURE_256' => $signature, 'CONTENT_TYPE' => 'application/json'], $payload)
            ->assertOk()->assertJsonPath('processed', 0);
        $this->assertSame(1, DB::table('TravelEnquiry')->count());
        $this->call('POST', '/api/v1/whatsapp/webhook', [], [], [],
            ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.str_repeat('0', 64), 'CONTENT_TYPE' => 'application/json'], $payload)
            ->assertUnauthorized();
    }

    public function test_delivery_status_webhook_updates_test_message_and_stores_failure_reason(): void
    {
        $this->seedData();
        config()->set('atlas.whatsapp.app_secret', 'test-secret');
        DB::table('WhatsAppTestMessageStatus')->insert([
            'id' => 'test-message-row', 'accountBookId' => 'company', 'phoneNumberId' => '123456',
            'recipientPhone' => '60123456789', 'templateName' => 'test_template', 'templateLanguage' => 'en',
            'providerMessageId' => 'wamid.test-123', 'status' => 'ACCEPTED',
            'createdAt' => now(), 'updatedAt' => now(),
        ]);
        $payload = json_encode(['object' => 'whatsapp_business_account', 'entry' => [[
            'changes' => [['value' => ['metadata' => ['phone_number_id' => '123456'], 'statuses' => [[
                'id' => 'wamid.test-123', 'status' => 'failed',
                'errors' => [['code' => 131049, 'title' => 'Message not delivered', 'message' => 'Meta could not deliver this marketing message.']],
            ]]]]],
        ]]], JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $payload, 'test-secret');

        $this->call('POST', '/api/v1/whatsapp/webhook', [], [], [],
            ['HTTP_X_HUB_SIGNATURE_256' => $signature, 'CONTENT_TYPE' => 'application/json'], $payload)->assertOk();

        $this->assertDatabaseHas('WhatsAppTestMessageStatus', [
            'id' => 'test-message-row', 'status' => 'FAILED', 'providerErrorCode' => '131049',
            'providerError' => 'Message not delivered Meta could not deliver this marketing message.',
        ]);
    }

    private function seedData(): void
    {
        Schema::create('AccountBook', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('code');
            $table->string('baseCurrency');
            $table->boolean('active');
        });
        Schema::create('User', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('role');
            $table->boolean('active');
            $table->dateTime('createdAt')->nullable();
        });
        Schema::create('WhatsAppNumberMapping', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('phoneNumberId');
            $table->string('displayPhoneNumber');
            $table->string('assignedStaffId')->nullable();
            $table->string('targetPackageName')->nullable();
            $table->boolean('isActive');
        });
        $statusMigration = require base_path('database/migrations/2026_10_31_000001_create_whatsapp_test_message_statuses_table.php');
        $statusMigration->up();
        Schema::create('TravelEnquiry', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('reference');
            $table->string('customerName');
            $table->string('phone');
            $table->string('source');
            $table->string('requestedDestination')->nullable();
            $table->integer('travelers');
            $table->text('notes');
            $table->string('status');
            $table->string('assignedToUserId');
            $table->dateTime('createdAt');
            $table->dateTime('updatedAt');
        });
        Schema::create('TravelConversation', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('mappingId');
            $table->string('customerPhone');
            $table->string('customerName')->nullable();
            $table->string('enquiryId');
            $table->string('assignedToUserId');
            $table->string('status');
            $table->dateTime('firstInboundAt')->nullable();
            $table->dateTime('firstStaffResponseAt')->nullable();
            $table->dateTime('lastInboundAt');
            $table->dateTime('optedOutAt')->nullable();
            $table->dateTime('createdAt');
            $table->dateTime('updatedAt');
        });
        Schema::create('TravelCommunicationLog', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('conversationId');
            $table->string('enquiryId');
            $table->string('senderType');
            $table->string('providerMessageId');
            $table->string('messageType');
            $table->text('body');
            $table->string('status');
            $table->dateTime('createdAt');
        });
        DB::table('AccountBook')->insert(['id' => 'company', 'name' => 'Atlas', 'code' => 'AT', 'baseCurrency' => 'MYR', 'active' => true]);
        DB::table('User')->insert(['id' => 'staff', 'accountBookId' => 'company', 'role' => 'CLERK', 'active' => true]);
        DB::table('WhatsAppNumberMapping')->insert(['id' => 'mapping', 'accountBookId' => 'company',
            'phoneNumberId' => '123456', 'displayPhoneNumber' => '+60122222222', 'assignedStaffId' => 'staff',
            'targetPackageName' => 'Korea', 'isActive' => true]);
    }
}
