<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AtlasAccessTest extends TestCase
{
    public function test_existing_node_bcrypt_password_can_sign_in_with_mixed_case_email(): void
    {
        $user = $this->seedCompanies();
        $nodeHash = '$2a$'.substr(password_hash('test-password', PASSWORD_BCRYPT), 4);
        DB::table('User')->where('id', $user->id)->update(['passwordHash' => $nodeHash]);

        $this->post('/login', ['email' => strtoupper($user->email), 'password' => 'test-password'])
            ->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        $this->assertSame($nodeHash, DB::table('User')->where('id', $user->id)->value('passwordHash'));
    }

    public function test_staff_sees_only_own_company_enquiries(): void
    {
        $user = $this->seedCompanies();
        $response = $this->actingAs($user)->get('/modules/travel/enquiries');

        $response->assertOk()->assertSee('EN-OWN')->assertDontSee('EN-OTHER');
    }

    public function test_staff_cannot_open_another_company_enquiry(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->get('/travel/enquiries/enquiry-other/edit')->assertNotFound();
    }

    public function test_staff_cannot_open_finance_records(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->get('/modules/finance/invoices')->assertForbidden();
    }

    public function test_staff_can_create_an_enquiry_only_in_their_company(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries', [
            'customerName' => 'New Lead', 'travelers' => 2, 'status' => 'NEW',
        ])->assertRedirect('/modules/travel/enquiries');

        $created = DB::table('TravelEnquiry')->where('customerName', 'New Lead')->first();
        $this->assertNotNull($created);
        $this->assertSame('company-own', $created->accountBookId);
        $this->assertSame('staff-own', $created->assignedToUserId);
    }

    public function test_selected_company_membership_role_overrides_primary_role(): void
    {
        $user = $this->seedCompanies();
        DB::table('User')->where('id', $user->id)->update(['role' => 'OWNER']);
        DB::table('AtlasCompanyMembership')->insert([
            'id' => 'membership-other', 'userId' => $user->id, 'accountBookId' => 'company-other', 'role' => 'VIEWER', 'active' => true,
        ]);

        $this->actingAs($user)->withSession(['atlas_account_book_id' => 'company-other'])
            ->get('/modules/finance/invoices')->assertForbidden();
    }

    private function seedCompanies(): User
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
            $table->string('email');
            $table->string('name');
            $table->string('passwordHash');
            $table->string('role');
            $table->string('accountBookId');
            $table->boolean('active');
        });
        Schema::create('AtlasCompanyMembership', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('userId');
            $table->string('accountBookId');
            $table->string('role');
            $table->boolean('active');
        });
        Schema::create('TravelEnquiry', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('reference');
            $table->string('customerName');
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('source')->nullable();
            $table->string('requestedDestination')->nullable();
            $table->date('requestedTravelDate')->nullable();
            $table->integer('travelers')->default(1);
            $table->text('notes')->nullable();
            $table->string('status');
            $table->string('assignedToUserId');
            $table->dateTime('followUpAt')->nullable();
            $table->dateTime('createdAt');
            $table->dateTime('updatedAt')->nullable();
        });

        DB::table('AccountBook')->insert([
            ['id' => 'company-own', 'name' => 'Own Company', 'code' => 'OWN', 'baseCurrency' => 'MYR', 'active' => true],
            ['id' => 'company-other', 'name' => 'Other Company', 'code' => 'OTHER', 'baseCurrency' => 'MYR', 'active' => true],
        ]);
        DB::table('User')->insert([
            'id' => 'staff-own', 'email' => 'staff@example.test', 'name' => 'Staff', 'passwordHash' => password_hash('test-password', PASSWORD_BCRYPT),
            'role' => 'CLERK', 'accountBookId' => 'company-own', 'active' => true,
        ]);
        DB::table('TravelEnquiry')->insert([
            ['id' => 'enquiry-own', 'accountBookId' => 'company-own', 'reference' => 'EN-OWN', 'customerName' => 'Own Lead', 'status' => 'NEW', 'assignedToUserId' => 'staff-own', 'createdAt' => now()],
            ['id' => 'enquiry-other', 'accountBookId' => 'company-other', 'reference' => 'EN-OTHER', 'customerName' => 'Other Lead', 'status' => 'NEW', 'assignedToUserId' => 'staff-own', 'createdAt' => now()],
        ]);

        return User::query()->findOrFail('staff-own');
    }
}
