<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ClaimWorkflowTest extends TestCase
{
    private const EMPLOYEE_ID = '11111111-1111-4111-8111-111111111111';

    public function test_employee_submits_claim_and_manager_approves(): void
    {
        $this->seedCompany();
        $this->actingAs(User::query()->findOrFail('staff'))->post('/hr/claims', [
            'employeeId' => self::EMPLOYEE_ID, 'claimDate' => '2026-10-16', 'category' => 'Travel',
            'description' => 'Airport transfer', 'amount' => '85.00',
        ])->assertRedirect('/modules/hr/claims');
        $claim = DB::table('AtlasHrClaim')->first();
        $this->assertSame('company', $claim->accountBookId);
        $this->assertSame('PENDING', $claim->status);
        $this->assertSame('staff', $claim->created_by_id);
        $this->assertSame(now()->toDateString(), $claim->created_at);
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('accountBookId');
            $table->binary('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
        });
        $this->actingAs(User::query()->findOrFail('manager'))->get('/hr/claims/'.$claim->id.'/edit')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('claim.createdBy', 'Staff')->where('claim.created_at', $claim->created_at));
        $this->get('/modules/hr/claims')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rows.data.0.createdBy', 'Staff')->where('rows.data.0.created_at', $claim->created_at));
        $this->actingAs(User::query()->findOrFail('staff'))->put('/hr/claims/'.$claim->id, [
            'employeeId' => self::EMPLOYEE_ID, 'claimDate' => '2026-10-16', 'category' => 'Travel', 'description' => 'Airport transfer', 'amount' => '85.00',
            'created_by_id' => 'manager', 'created_at' => '2000-01-01',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('AtlasHrClaim', ['id' => $claim->id, 'created_by_id' => 'staff', 'created_at' => $claim->created_at]);

        DB::table('AtlasHrSetting')->insert([
            'id' => 'approval-reason', 'accountBookId' => 'company', 'key' => 'claims-approval',
            'data' => json_encode(['requireReason' => true]),
        ]);

        $this->actingAs(User::query()->findOrFail('manager'))->post("/hr/claims/{$claim->id}/decision", ['decision' => 'APPROVED'])
            ->assertRedirect('/modules/hr/claims');
        $this->assertSame('APPROVED', DB::table('AtlasHrClaim')->where('id', $claim->id)->value('status'));
        $this->actingAs(User::query()->findOrFail('manager'))->put("/hr/claims/{$claim->id}", [
            'employeeId' => self::EMPLOYEE_ID, 'claimDate' => '2026-10-16', 'category' => 'Travel',
            'description' => 'Changed transfer', 'amount' => '85.00',
        ])->assertSessionHasErrors('claim');
    }

    public function test_claim_listing_shows_employee_name(): void
    {
        $this->seedCompany();
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('accountBookId');
            $table->binary('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
        });
        $this->actingAs(User::query()->findOrFail('staff'))->post('/hr/claims', [
            'employeeId' => self::EMPLOYEE_ID, 'claimDate' => '2026-10-16', 'category' => 'Travel',
            'description' => 'Airport transfer', 'amount' => '85.00',
        ])->assertRedirect('/modules/hr/claims');

        $this->actingAs(User::query()->findOrFail('manager'))->get('/modules/hr/claims')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Modules/Resource')
                ->where('columns.0', 'employeeName')
                ->where('rows.total', 1)
                ->where('rows.data.0.employeeName', 'Staff'));
    }

    public function test_category_transaction_limit_is_enforced(): void
    {
        $this->seedCompany();
        DB::table('AtlasHrSetting')->insert([
            'id' => 'claims-general', 'accountBookId' => 'company', 'key' => 'claims-general',
            'data' => json_encode(['categories' => [['name' => 'Travel', 'enabled' => true, 'transactionLimit' => 50]]]),
        ]);
        $this->actingAs(User::query()->findOrFail('staff'))->post('/hr/claims', [
            'employeeId' => self::EMPLOYEE_ID, 'claimDate' => '2026-10-16', 'category' => 'Travel',
            'description' => 'Airport transfer', 'amount' => '85.00',
        ])->assertSessionHasErrors('amount');
        $this->assertSame(0, DB::table('AtlasHrClaim')->count());
    }

    public function test_required_custom_claim_field_is_enforced(): void
    {
        $this->seedCompany();
        DB::table('AtlasHrSetting')->insert([
            'id' => 'claims-custom-fields', 'accountBookId' => 'company', 'key' => 'claims-custom-fields',
            'data' => json_encode(['fields' => [['name' => 'Project', 'type' => 'text', 'required' => true]]]),
        ]);
        $this->actingAs(User::query()->findOrFail('staff'))->post('/hr/claims', [
            'employeeId' => self::EMPLOYEE_ID, 'claimDate' => '2026-10-16', 'category' => 'Travel',
            'description' => 'Airport transfer', 'amount' => '85.00',
        ])->assertSessionHasErrors('customValues');
    }

    private function seedCompany(): void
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
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('userId')->nullable();
            $table->string('managerUserId')->nullable();
            $table->string('employeeNo');
            $table->string('fullName');
            $table->string('employmentStatus');
        });
        Schema::create('AtlasHrSetting', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('key');
            $table->json('data');
        });
        Schema::create('AtlasHrClaim', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('employeeId');
            $table->date('claimDate');
            $table->string('category');
            $table->text('description');
            $table->decimal('amount', 18, 2);
            $table->string('receiptRef')->nullable();
            $table->decimal('distanceKm', 18, 2)->nullable();
            $table->json('customValues')->nullable();
            $table->string('attachmentName')->nullable();
            $table->string('attachmentMime')->nullable();
            $table->binary('attachmentData')->nullable();
            $table->string('status');
            $table->integer('approvalStep');
            $table->json('reviewTrail')->nullable();
            $table->string('reviewedById')->nullable();
            $table->dateTime('reviewedAt')->nullable();
            $table->dateTime('createdAt')->nullable();
            $table->dateTime('updatedAt')->nullable();
        });
        DB::table('AccountBook')->insert(['id' => 'company', 'name' => 'Atlas', 'code' => 'ATL', 'baseCurrency' => 'MYR', 'active' => true]);
        DB::table('User')->insert([
            ['id' => 'staff', 'email' => 'staff@example.test', 'name' => 'Staff', 'passwordHash' => 'hash', 'role' => 'CLERK', 'accountBookId' => 'company', 'active' => true],
            ['id' => 'manager', 'email' => 'manager@example.test', 'name' => 'Manager', 'passwordHash' => 'hash', 'role' => 'ADMIN', 'accountBookId' => 'company', 'active' => true],
        ]);
        DB::table('AtlasEmployee')->insert(['id' => self::EMPLOYEE_ID, 'accountBookId' => 'company', 'userId' => 'staff', 'managerUserId' => 'manager', 'employeeNo' => 'E-1', 'fullName' => 'Staff', 'employmentStatus' => 'ACTIVE']);
    }
}
