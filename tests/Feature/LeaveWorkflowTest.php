<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class LeaveWorkflowTest extends TestCase
{
    private const EMPLOYEE_ID = '11111111-1111-4111-8111-111111111111';

    private const OTHER_EMPLOYEE_ID = '22222222-2222-4222-8222-222222222222';

    public function test_employee_can_apply_and_manager_can_approve(): void
    {
        $this->seedCompany();
        $employee = User::query()->findOrFail('staff');
        $manager = User::query()->findOrFail('manager');

        $this->actingAs($employee)->post('/hr/leave', [
            'employeeId' => self::EMPLOYEE_ID, 'leaveType' => 'Annual', 'startDate' => '2026-11-16', 'endDate' => '2026-11-17',
        ])->assertRedirect('/modules/hr/leave');

        $row = DB::table('AtlasHrLeaveRequest')->first();
        $this->assertSame('company', $row->accountBookId);
        $this->assertSame('PENDING', $row->status);
        $this->assertSame('staff', $row->created_by_id);
        $this->assertSame(now()->toDateString(), $row->created_at);
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('accountBookId');
            $table->binary('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
        });
        $this->actingAs(User::query()->findOrFail('manager'))->get('/hr/leave/'.$row->id.'/edit')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('leave.createdBy', 'Staff')->where('leave.created_at', $row->created_at));
        $this->get('/modules/hr/leave')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rows.data.0.createdBy', 'Staff')->where('rows.data.0.created_at', $row->created_at));
        $this->actingAs(User::query()->findOrFail('staff'))->put('/hr/leave/'.$row->id, [
            'employeeId' => self::EMPLOYEE_ID, 'leaveType' => 'Annual', 'startDate' => '2026-11-16', 'endDate' => '2026-11-17',
            'created_by_id' => 'manager', 'created_at' => '2000-01-01',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('AtlasHrLeaveRequest', ['id' => $row->id, 'created_by_id' => 'staff', 'created_at' => $row->created_at]);

        DB::table('AtlasHrSetting')->insert([
            'id' => 'approval-reason', 'accountBookId' => 'company', 'key' => 'leave-approval',
            'data' => json_encode(['requireReason' => true]),
        ]);

        $this->actingAs($manager)->post("/hr/leave/{$row->id}/decision", ['decision' => 'APPROVED'])
            ->assertRedirect('/modules/hr/leave');
        $this->assertSame('APPROVED', DB::table('AtlasHrLeaveRequest')->where('id', $row->id)->value('status'));
        $this->actingAs($manager)->put("/hr/leave/{$row->id}", [
            'employeeId' => self::EMPLOYEE_ID, 'leaveType' => 'Annual',
            'startDate' => '2026-11-16', 'endDate' => '2026-11-17',
        ])->assertSessionHasErrors('leave');
    }

    public function test_employee_cannot_apply_for_another_employee_or_approve_own_request(): void
    {
        $this->seedCompany();
        $employee = User::query()->findOrFail('staff');
        $this->actingAs($employee)->post('/hr/leave', [
            'employeeId' => self::OTHER_EMPLOYEE_ID, 'leaveType' => 'Annual', 'startDate' => '2026-11-16', 'endDate' => '2026-11-17',
        ])->assertNotFound();
        $this->actingAs($employee)->post('/hr/leave', [
            'employeeId' => self::EMPLOYEE_ID, 'leaveType' => 'Annual', 'startDate' => '2026-11-16', 'endDate' => '2026-11-17',
        ])->assertRedirect();
        $id = DB::table('AtlasHrLeaveRequest')->value('id');
        $this->actingAs($employee)->post("/hr/leave/{$id}/decision", ['decision' => 'APPROVED'])->assertForbidden();
    }

    public function test_leave_policy_entitlement_and_attachment_are_enforced(): void
    {
        $this->seedCompany();
        DB::table('AtlasHrSetting')->insert([
            'id' => 'policy', 'accountBookId' => 'company', 'key' => 'leave-policies',
            'data' => json_encode(['policies' => [['name' => 'Sick', 'enabled' => true, 'entitlementDays' => 1, 'attachmentRequired' => true]]]),
        ]);
        $this->actingAs(User::query()->findOrFail('staff'))->post('/hr/leave', [
            'employeeId' => self::EMPLOYEE_ID, 'leaveType' => 'Sick', 'startDate' => '2026-11-16', 'endDate' => '2026-11-17',
        ])->assertSessionHasErrors('attachment');
    }

    public function test_leave_record_from_another_company_is_hidden(): void
    {
        $this->seedCompany();
        DB::table('AtlasHrLeaveRequest')->insert([
            'id' => 'foreign-leave', 'accountBookId' => 'other-company', 'employeeId' => self::OTHER_EMPLOYEE_ID,
            'leaveType' => 'Annual', 'startDate' => '2026-11-16', 'endDate' => '2026-11-17',
            'status' => 'PENDING', 'approvalStep' => 0,
        ]);
        $this->actingAs(User::query()->findOrFail('manager'))->get('/hr/leave/foreign-leave/edit')->assertNotFound();
    }

    public function test_leave_listing_shows_employee_names_without_exposing_another_company(): void
    {
        $this->seedCompany();
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('accountBookId');
            $table->binary('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
        });
        foreach ([['own', 'company', self::EMPLOYEE_ID], ['mismatched', 'company', self::OTHER_EMPLOYEE_ID], ['foreign', 'other-company', self::OTHER_EMPLOYEE_ID]] as [$id, $companyId, $employeeId]) {
            DB::table('AtlasHrLeaveRequest')->insert([
                'id' => $id, 'accountBookId' => $companyId, 'employeeId' => $employeeId,
                'leaveType' => 'Annual', 'startDate' => '2026-11-16', 'endDate' => '2026-11-17',
                'status' => 'PENDING', 'approvalStep' => 0,
            ]);
        }
        $this->actingAs(User::query()->findOrFail('manager'))->get('/modules/hr/leave')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Modules/Resource')
                ->where('columns.0', 'employeeName')->where('rows.total', 2)
                ->where('rows.data', function ($data): bool {
                    $rows = collect($data)->keyBy('id');

                    return $rows['own']['employeeName'] === 'Staff'
                        && $rows['mismatched']['employeeName'] === null && ! $rows->has('foreign');
                }));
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
            $table->date('startDate')->nullable();
        });
        Schema::create('AtlasHrSetting', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('key');
            $table->json('data');
        });
        Schema::create('AtlasHrLeaveRequest', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('employeeId');
            $table->string('leaveType');
            $table->date('startDate');
            $table->date('endDate');
            $table->text('reason')->nullable();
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
        DB::table('AtlasEmployee')->insert([
            ['id' => self::EMPLOYEE_ID, 'accountBookId' => 'company', 'userId' => 'staff', 'managerUserId' => 'manager', 'employeeNo' => 'E-1', 'fullName' => 'Staff', 'employmentStatus' => 'ACTIVE', 'startDate' => '2026-01-01'],
            ['id' => self::OTHER_EMPLOYEE_ID, 'accountBookId' => 'other-company', 'userId' => null, 'managerUserId' => null, 'employeeNo' => 'E-2', 'fullName' => 'Other', 'employmentStatus' => 'ACTIVE', 'startDate' => '2026-01-01'],
        ]);
    }
}
