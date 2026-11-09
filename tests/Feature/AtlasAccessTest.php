<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\UserIdentityProtection;
use App\Services\Hr\EmployeeAccessService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AtlasAccessTest extends TestCase
{
    public function test_claim_import_validates_unique_employee_date_category_and_rolls_back(): void
    {
        $user = $this->seedEmployeeAdmin();
        Schema::create('AtlasHrSetting', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('key');
            $table->text('data');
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
            $table->text('customValues')->nullable();
            $table->string('status');
            $table->integer('approvalStep');
            $table->timestamp('createdAt');
            $table->timestamp('updatedAt');
        });
        DB::table('AtlasEmployee')->insert([
            'id' => '11111111-1111-4111-8111-111111111111', 'accountBookId' => 'company-own',
            'employeeNo' => 'EMP-1', 'fullName' => 'Amina Rehman', 'employmentStatus' => 'ACTIVE',
        ]);
        DB::table('AtlasHrSetting')->insert([
            'id' => 'claims-general', 'accountBookId' => 'company-own', 'key' => 'claims-general',
            'data' => json_encode(['categories' => [['name' => 'Travel', 'enabled' => true]]]),
        ]);
        $row = ['employee' => 'Amina Rehman · EMP-1', 'claimDate' => '5/11/2027',
            'category' => 'Travel', 'amount' => '10.00', 'description' => 'Taxi fare'];

        $this->actingAs($user)->post('/hr/claims/import', ['rows' => [$row, $row]])
            ->assertSessionHasErrors(['rows.1.claimDate']);
        $this->assertSame(0, DB::table('AtlasHrClaim')->count());

        $this->actingAs($user)->post('/hr/claims/import', ['rows' => [$row, [...$row, 'claimDate' => '31/02/2027']]])
            ->assertSessionHasErrors(['rows.1.claimDate']);
        $this->actingAs($user)->post('/hr/claims/import', ['rows' => [$row, [...$row, 'category' => 'Unknown']]])
            ->assertSessionHasErrors(['rows.1.category']);
        $this->assertSame(0, DB::table('AtlasHrClaim')->count());

        $this->actingAs($user)->post('/hr/claims/import', ['rows' => [$row]])
            ->assertRedirect('/modules/hr/claims');
        $this->assertSame('2027-11-05', DB::table('AtlasHrClaim')->value('claimDate'));

        $this->actingAs($user)->post('/hr/claims/import', ['rows' => [$row]])
            ->assertSessionHasErrors(['rows.0.claimDate']);
        $this->assertSame(1, DB::table('AtlasHrClaim')->count());
    }

    public function test_leave_import_validates_duplicates_and_rolls_back_the_batch(): void
    {
        $user = $this->seedEmployeeAdmin();
        Schema::create('AtlasHrSetting', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('key');
            $table->text('data');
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
            $table->string('status');
            $table->integer('approvalStep');
            $table->timestamp('createdAt');
            $table->timestamp('updatedAt');
        });
        DB::table('AtlasEmployee')->insert([
            'id' => '11111111-1111-4111-8111-111111111111', 'accountBookId' => 'company-own',
            'employeeNo' => 'EMP-1', 'fullName' => 'Amina Rehman', 'employmentStatus' => 'ACTIVE',
        ]);
        DB::table('AtlasHrSetting')->insert([
            'id' => 'leave-policies', 'accountBookId' => 'company-own', 'key' => 'leave-policies',
            'data' => json_encode(['policies' => [['name' => 'Annual leave', 'enabled' => true, 'entitlementDays' => 0]]]),
        ]);
        $row = ['employee' => 'Amina Rehman · EMP-1', 'leaveType' => 'Annual leave',
            'startDate' => '5/11/2027', 'endDate' => '6/11/2027', 'reason' => null];

        $this->actingAs($user)->post('/hr/leave/import', ['rows' => [$row, $row]])
            ->assertSessionHasErrors(['rows.1.startDate']);
        $this->assertSame(0, DB::table('AtlasHrLeaveRequest')->count());

        $this->actingAs($user)->post('/hr/leave/import', ['rows' => [$row]])
            ->assertRedirect('/modules/hr/leave');
        $this->assertSame('2027-11-05', DB::table('AtlasHrLeaveRequest')->value('startDate'));

        $this->actingAs($user)->post('/hr/leave/import', ['rows' => [$row]])
            ->assertSessionHasErrors(['rows.0.startDate']);
        $this->assertSame(1, DB::table('AtlasHrLeaveRequest')->count());
    }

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
        $response->assertInertia(fn (AssertableInertia $page) => $page->component('Modules/Resource')
            ->where('enquiryAssigneeEmails.0', 'staff@example.test'));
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
        $this->assertSame($user->id, $created->created_by_id);
        $this->assertSame(now()->toDateString(), $created->created_at);
        $this->actingAs($user)->get('/travel/enquiries/'.$created->id.'/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('enquiry.createdBy', 'Staff')->where('enquiry.created_at', $created->created_at));
        $this->actingAs($user)->get('/modules/travel/enquiries')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rows.data', fn ($rows): bool => collect($rows)->contains(fn ($row): bool => $row['id'] === $created->id && $row['createdBy'] === 'Staff' && $row['created_at'] === $created->created_at)));
        $this->actingAs($user)->put('/travel/enquiries/'.$created->id, [
            'customerName' => 'Updated Lead', 'travelers' => 2, 'status' => 'NEW',
            'created_by_id' => 'someone-else', 'created_at' => '2000-01-01',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('TravelEnquiry', ['id' => $created->id, 'created_by_id' => $user->id, 'created_at' => $created->created_at]);
    }

    public function test_employee_form_accepts_day_month_year_dates_and_validates_date_order(): void
    {
        $user = $this->seedEmployeeAdmin();
        $form = ['employeeNo' => 'EMP-1', 'fullName' => 'Amina Rehman', 'email' => 'employee@example.test', 'employmentStatus' => 'ACTIVE',
            'citizenship' => 'MY', 'branchId' => null, 'startDate' => '20/11/2026',
            'endDate' => null, 'dateOfBirth' => '15/06/1994'];

        $this->actingAs($user)->post('/hr/employees', [...$form, 'email' => ''])->assertSessionHasErrors('email');
        $this->post('/hr/employees', [...$form, 'email' => 'invalid'])->assertSessionHasErrors('email');
        $this->actingAs($user)->post('/hr/employees', $form)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('AtlasEmployee', ['employeeNo' => 'EMP-1', 'startDate' => '2026-11-20',
            'dateOfBirth' => '1994-06-15', 'created_by_id' => $user->id, 'created_at' => now()->toDateString()]);

        $employeeId = DB::table('AtlasEmployee')->where('employeeNo', 'EMP-1')->value('id');
        $this->get('/hr/employees/'.$employeeId.'/edit')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('employee.createdBy', $user->name)->where('employee.created_at', now()->toDateString()));
        $this->get('/modules/hr/employees')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rows.data.0.createdBy', $user->name)->where('rows.data.0.created_at', now()->toDateString()));

        $this->put('/hr/employees/'.$employeeId, [...$form, 'endDate' => '21/11/2026', 'created_by_id' => 'other', 'created_at' => '2000-01-01'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('AtlasEmployee', ['id' => $employeeId, 'endDate' => '2026-11-21', 'created_by_id' => $user->id, 'created_at' => now()->toDateString()]);

        $this->put('/hr/employees/'.$employeeId, [...$form, 'email' => ''])->assertSessionHasErrors('email');
        $this->put('/hr/employees/'.$employeeId, [...$form, 'endDate' => '19/11/2026'])
            ->assertSessionHasErrors('endDate');
        $this->put('/hr/employees/'.$employeeId, [...$form, 'startDate' => '2026-11-20'])
            ->assertSessionHasErrors('startDate');
    }

    public function test_terminating_an_employee_disables_login_existing_access_and_pending_invitations(): void
    {
        $admin = $this->seedEmployeeAdmin();
        (require database_path('migrations/2026_11_04_183238_create_atlas_user_invitations_table.php'))->up();
        DB::table('User')->insert(['id' => 'employee-login', 'name' => 'Employee Login', 'email' => 'employee-login@example.test',
            'passwordHash' => password_hash('EmployeePassword123!', PASSWORD_BCRYPT), 'role' => 'CLERK', 'accountBookId' => 'company-own', 'active' => true]);
        DB::table('AtlasCompanyMembership')->insert(['id' => 'employee-membership', 'userId' => 'employee-login', 'accountBookId' => 'company-own', 'role' => 'CLERK', 'active' => true]);
        DB::table('AtlasEmployee')->insert(['id' => 'terminate-employee', 'accountBookId' => 'company-own', 'userId' => 'employee-login',
            'employeeNo' => 'EMP-TERM', 'fullName' => 'Employee Login', 'email' => 'employee-login@example.test', 'employmentStatus' => 'ACTIVE']);
        DB::table('AtlasUserInvitation')->insert(['userId' => 'employee-login', 'email' => 'employee-login@example.test',
            'tokenHash' => hash('sha256', str_repeat('a', 64)), 'expiresAt' => now()->addDay(), 'createdAt' => now()]);
        $employeeUser = User::query()->findOrFail('employee-login');
        $this->actingAs($admin)->post('/hr/employees/terminate-employee/terminate')->assertSessionHasNoErrors()->assertRedirect('/modules/hr/employees');
        $this->assertDatabaseHas('AtlasEmployee', ['id' => 'terminate-employee', 'employmentStatus' => 'TERMINATED', 'endDate' => now()->toDateString()]);
        $this->assertDatabaseHas('User', ['id' => 'employee-login', 'active' => false]);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => 'employee-membership', 'active' => false]);
        $this->assertDatabaseCount('AtlasUserInvitation', 0);
        $this->actingAs($employeeUser)->get('/modules/travel/enquiries')->assertRedirect('/login');
        $this->assertGuest();
        $this->post('/login', ['email' => 'employee-login@example.test', 'password' => 'EmployeePassword123!'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/account/setup/'.str_repeat('a', 64), ['password' => 'NewEmployeePassword123!', 'password_confirmation' => 'NewEmployeePassword123!'])
            ->assertSessionHasErrors('invitation');
    }

    public function test_marking_an_employee_inactive_in_the_form_disables_the_linked_login(): void
    {
        $admin = $this->seedEmployeeAdmin();
        (require database_path('migrations/2026_11_04_183238_create_atlas_user_invitations_table.php'))->up();
        $userId = (string) Str::uuid();
        DB::table('User')->insert(['id' => $userId, 'name' => 'Linked Employee', 'email' => 'linked-employee@example.test',
            'passwordHash' => 'unused', 'role' => 'CLERK', 'accountBookId' => 'company-own', 'active' => true]);
        $form = ['employeeNo' => 'EMP-LINK', 'fullName' => 'Linked Employee', 'email' => 'linked-employee@example.test',
            'employmentStatus' => 'ACTIVE', 'citizenship' => 'MY', 'branchId' => null, 'userId' => $userId];
        $this->actingAs($admin)->post('/hr/employees', $form)->assertSessionHasNoErrors();
        $id = DB::table('AtlasEmployee')->where('employeeNo', 'EMP-LINK')->value('id');
        $inactive = [...$form, 'employmentStatus' => 'TERMINATED'];
        $this->put('/hr/employees/'.$id, $inactive)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('User', ['id' => $userId, 'active' => false]);
        $this->get('/hr/employees/'.$id.'/edit')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('employee.employmentStatus', 'TERMINATED')->where('userAccounts.0.id', $userId));
        $this->put('/hr/employees/'.$id, $inactive)->assertSessionHasNoErrors();
        $this->put('/hr/employees/'.$id, $form)->assertSessionHasErrors('employmentStatus');
    }

    public function test_employee_termination_rejects_unauthorized_cross_company_and_self_requests(): void
    {
        $admin = $this->seedEmployeeAdmin();
        DB::table('AtlasEmployee')->insert(['id' => 'foreign-employee', 'accountBookId' => 'company-other', 'fullName' => 'Foreign', 'employmentStatus' => 'ACTIVE']);
        $this->actingAs($admin)->post('/hr/employees/foreign-employee/terminate')->assertNotFound();
        DB::table('AtlasEmployee')->insert(['id' => 'self-employee', 'accountBookId' => 'company-own', 'userId' => $admin->id, 'fullName' => 'Self', 'employmentStatus' => 'ACTIVE']);
        $this->post('/hr/employees/self-employee/terminate')->assertSessionHasErrors('employee');
        $this->assertDatabaseHas('User', ['id' => $admin->id, 'active' => true]);
        DB::table('User')->where('id', $admin->id)->update(['role' => 'CLERK']);
        $this->actingAs($admin->fresh())->post('/hr/employees/self-employee/terminate')->assertForbidden();
    }

    public function test_employee_termination_and_inactive_updates_cannot_disable_a_platform_owner_or_memberships(): void
    {
        $admin = $this->seedEmployeeAdmin();
        (require database_path('migrations/2026_11_08_072633_add_is_platform_owner_to_user_table.php'))->up();
        $userId = (string) Str::uuid();
        DB::table('User')->insert(['id' => $userId, 'name' => 'Protected Owner', 'email' => 'protected@example.test',
            'passwordHash' => 'unchanged', 'role' => 'CLERK', 'accountBookId' => 'company-own', 'active' => true, 'is_platform_owner' => true]);
        DB::table('AtlasCompanyMembership')->insert([
            ['id' => 'protected-own', 'userId' => $userId, 'accountBookId' => 'company-own', 'role' => 'CLERK', 'active' => true],
            ['id' => 'protected-other', 'userId' => $userId, 'accountBookId' => 'company-other', 'role' => 'CLERK', 'active' => true],
        ]);
        DB::table('AtlasEmployee')->insert(['id' => 'protected-employee', 'accountBookId' => 'company-own', 'userId' => $userId,
            'employeeNo' => 'PROTECTED', 'fullName' => 'Protected Owner', 'email' => 'protected@example.test', 'employmentStatus' => 'ACTIVE', 'citizenship' => 'MY']);
        $before = (array) DB::table('AtlasEmployee')->where('id', 'protected-employee')->first();
        $this->actingAs($admin)->post('/hr/employees/protected-employee/terminate')->assertForbidden();
        $this->put('/hr/employees/protected-employee', ['employeeNo' => 'PROTECTED', 'fullName' => 'Protected Owner',
            'email' => 'protected@example.test', 'employmentStatus' => 'TERMINATED', 'citizenship' => 'MY', 'branchId' => null, 'userId' => $userId])->assertForbidden();
        $this->assertSame($before, (array) DB::table('AtlasEmployee')->where('id', 'protected-employee')->first());
        $this->assertDatabaseHas('User', ['id' => $userId, 'active' => true, 'is_platform_owner' => true, 'passwordHash' => 'unchanged']);
        $this->assertSame(2, DB::table('AtlasCompanyMembership')->where('userId', $userId)->where('active', true)->count());
        DB::table('User')->where('id', $userId)->update(['active' => false]);
        try {
            app(EmployeeAccessService::class)->disable('company-own', $userId);
            $this->fail('Even an inactive flagged owner must be protected.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertSame(2, DB::table('AtlasCompanyMembership')->where('userId', $userId)->where('active', true)->count());
    }

    /** Single-connection status recheck regression; not a database concurrency test. */
    public function test_employee_disable_rechecks_platform_status_inside_the_transaction(): void
    {
        $admin = $this->seedEmployeeAdmin();
        (require database_path('migrations/2026_11_08_072633_add_is_platform_owner_to_user_table.php'))->up();
        DB::table('User')->insert(['id' => 'newly-privileged', 'name' => 'Employee', 'email' => 'newly@example.test',
            'passwordHash' => 'unchanged', 'role' => 'CLERK', 'accountBookId' => 'company-own', 'active' => true]);
        DB::table('AtlasEmployee')->insert(['id' => 'newly-privileged-employee', 'accountBookId' => 'company-own', 'userId' => 'newly-privileged',
            'fullName' => 'Employee', 'employmentStatus' => 'ACTIVE']);
        DB::table('AtlasCompanyMembership')->insert(['id' => 'newly-membership', 'userId' => 'newly-privileged', 'accountBookId' => 'company-own', 'role' => 'CLERK', 'active' => true]);
        $protection = new class extends UserIdentityProtection
        {
            public bool $insideTransaction = false;

            public function lockUser(string $userId, ?string $companyId = null): User
            {
                $this->insideTransaction = DB::transactionLevel() > 0;
                DB::table('User')->where('id', $userId)->update(['is_platform_owner' => true]);

                return parent::lockUser($userId, $companyId);
            }
        };
        $this->app->instance(UserIdentityProtection::class, $protection);
        $this->actingAs($admin)->post('/hr/employees/newly-privileged-employee/terminate')->assertForbidden();
        $this->assertTrue($protection->insideTransaction);
        $this->assertDatabaseHas('User', ['id' => 'newly-privileged', 'active' => true]);
        $this->assertDatabaseHas('AtlasEmployee', ['id' => 'newly-privileged-employee', 'employmentStatus' => 'ACTIVE', 'endDate' => null]);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => 'newly-membership', 'active' => true]);
    }

    public function test_employee_codes_and_emails_are_unique_when_creating_updating_and_importing(): void
    {
        $user = $this->seedEmployeeAdmin();
        $form = ['employeeNo' => 'EMP-1', 'fullName' => 'First Employee', 'email' => 'first@example.test',
            'employmentStatus' => 'ACTIVE', 'citizenship' => 'MY', 'branchId' => null];
        $this->actingAs($user)->post('/hr/employees', $form)->assertSessionHasNoErrors();
        $id = DB::table('AtlasEmployee')->where('employeeNo', 'EMP-1')->value('id');
        $this->put('/hr/employees/'.$id, $form)->assertSessionHasNoErrors();
        $this->post('/hr/employees', [...$form, 'employeeNo' => ' emp-1 ', 'email' => 'different@example.test'])
            ->assertSessionHasErrors('employeeNo');
        $this->post('/hr/employees', [...$form, 'employeeNo' => 'EMP-2', 'email' => ' FIRST@example.test '])
            ->assertSessionHasErrors('email');
        $this->post('/hr/employees', [...$form, 'employeeNo' => 'EMP-2', 'email' => 'second@example.test'])
            ->assertSessionHasNoErrors();
        $secondId = DB::table('AtlasEmployee')->where('employeeNo', 'EMP-2')->value('id');
        $this->put('/hr/employees/'.$secondId, $form)->assertSessionHasErrors('employeeNo');
        $this->put('/hr/employees/'.$secondId, [...$form, 'employeeNo' => 'EMP-2'])->assertSessionHasErrors('email');
        $this->post('/hr/employees/import', ['rows' => [[...$form, 'employeeNo' => 'EMP-3', 'email' => 'FIRST@example.test']]])
            ->assertSessionHasErrors('rows.0.email');
        $this->post('/hr/employees/import', ['rows' => [
            [...$form, 'employeeNo' => 'EMP-3', 'email' => 'new@example.test'],
            [...$form, 'employeeNo' => 'EMP-4', 'email' => 'NEW@example.test'],
        ]])->assertSessionHasErrors('rows.1.email');
        $this->assertDatabaseCount('AtlasEmployee', 2);
    }

    public function test_employee_import_accepts_form_values_and_links_company_records(): void
    {
        $user = $this->seedEmployeeAdmin();

        $this->actingAs($user)->get('/modules/hr/employees')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Modules/Resource')
                ->where('employeeImportOptions.branches.0', 'HQ · Main Branch (HQ)')
                ->where('employeeImportOptions.managers.0', 'Staff')
                ->where('employeeImportOptions.logins.0', 'Staff'));

        $this->actingAs($user)->post('/hr/employees/import', ['rows' => [
            ['employeeNo' => 'EMP-1', 'fullName' => 'Amina Rehman', 'email' => 'employee@example.test', 'employmentStatus' => 'Active',
                'branchCode' => 'HQ · Main Branch (HQ)', 'managerName' => 'Staff', 'userName' => 'Staff',
                'citizenship' => 'MY', 'startDate' => '01/11/2026', 'dateOfBirth' => '15/06/1994', 'basicSalary' => '2500.50'],
        ]])->assertSessionHasNoErrors()->assertRedirect('/modules/hr/employees');

        $this->assertDatabaseHas('AtlasEmployee', ['employeeNo' => 'EMP-1', 'employmentStatus' => 'ACTIVE',
            'branchId' => 'branch-own', 'managerUserId' => 'staff-own', 'userId' => 'staff-own',
            'startDate' => '2026-11-01', 'dateOfBirth' => '1994-06-15', 'basicSalary' => '2500.50', 'created_by_id' => $user->id, 'created_at' => now()->toDateString()]);

        $this->get('/modules/hr/employees')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Modules/Resource')
                ->where('employeeImportOptions.logins', []));

        $this->post('/hr/employees/import', ['rows' => [
            ['employeeNo' => 'EMP-2', 'fullName' => 'Second employee', 'email' => 'second@example.test', 'employmentStatus' => 'On leave',
                'branchCode' => 'Head office / no branch', 'managerName' => 'No manager selected',
                'userName' => 'No login linked', 'citizenship' => 'MY'],
        ]])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('AtlasEmployee', ['employeeNo' => 'EMP-2', 'branchId' => 'branch-own',
            'managerUserId' => null, 'userId' => null]);
    }

    public function test_employee_import_reports_duplicate_ids_and_invalid_fields_without_saving(): void
    {
        $user = $this->seedEmployeeAdmin();

        $this->actingAs($user)->post('/hr/employees/import', ['rows' => [
            ['employeeNo' => 'EMP-1', 'fullName' => 'First', 'email' => 'employee@example.test', 'employmentStatus' => 'Active', 'citizenship' => 'MY'],
            ['employeeNo' => 'emp-1', 'fullName' => 'Second', 'email' => 'employee@example.test', 'employmentStatus' => 'Terminated',
                'citizenship' => 'MY', 'branchCode' => 'Missing branch', 'basicSalary' => 'not a number'],
        ]])->assertSessionHasErrors(['rows.1.basicSalary']);

        $this->post('/hr/employees/import', ['rows' => [
            ['employeeNo' => 'EMP-1', 'fullName' => 'First', 'email' => 'employee@example.test', 'employmentStatus' => 'Active', 'citizenship' => 'MY'],
            ['employeeNo' => 'emp-1', 'fullName' => 'Second', 'email' => 'employee@example.test', 'employmentStatus' => 'Terminated',
                'citizenship' => 'MY', 'branchCode' => 'Missing branch'],
        ]])->assertSessionHasErrors(['rows.1.employeeNo', 'rows.1.endDate', 'rows.1.branchCode']);

        $this->assertDatabaseCount('AtlasEmployee', 0);
    }

    public function test_employee_import_validates_day_month_year_dates_and_date_order(): void
    {
        $user = $this->seedEmployeeAdmin();

        $this->actingAs($user)->post('/hr/employees/import', ['rows' => [
            ['employeeNo' => 'EMP-1', 'fullName' => 'First', 'email' => 'employee@example.test', 'employmentStatus' => 'Active',
                'citizenship' => 'MY', 'startDate' => '31/02/2026', 'dateOfBirth' => 'not a date'],
        ]])->assertSessionHasErrors(['rows.0.startDate', 'rows.0.dateOfBirth']);

        $this->post('/hr/employees/import', ['rows' => [
            ['employeeNo' => 'EMP-1', 'fullName' => 'First', 'email' => 'employee@example.test', 'employmentStatus' => 'Terminated',
                'citizenship' => 'MY', 'startDate' => '20/11/2026', 'endDate' => '19/11/2026'],
        ]])->assertSessionHasErrors(['rows.0.endDate']);
        $this->assertDatabaseCount('AtlasEmployee', 0);
    }

    public function test_employee_import_rejects_duplicate_employee_ids_and_identity_numbers_in_file_and_company(): void
    {
        $user = $this->seedEmployeeAdmin();

        $this->actingAs($user)->post('/hr/employees/import', ['rows' => [
            ['employeeNo' => 'EMP-1', 'fullName' => 'First', 'email' => 'employee@example.test', 'employmentStatus' => 'Active',
                'citizenship' => 'MY', 'passportNumber' => 'A1234567', 'identityNumber' => 'ID123', 'taxNumber' => 'TIN123'],
            ['employeeNo' => ' emp-1 ', 'fullName' => 'Second', 'email' => 'employee@example.test', 'employmentStatus' => 'Active',
                'citizenship' => 'MY', 'passportNumber' => ' a1234567 ', 'identityNumber' => ' id123 ', 'taxNumber' => ' tin123 '],
        ]])->assertSessionHasErrors([
            'rows.1.employeeNo' => 'Employee ID is repeated in record 1.',
            'rows.1.passportNumber' => 'Passport number is repeated in record 1.',
            'rows.1.identityNumber' => 'Identity number is repeated in record 1.',
            'rows.1.taxNumber' => 'Tax number is repeated in record 1.',
        ]);
        $this->assertDatabaseCount('AtlasEmployee', 0);

        DB::table('AtlasEmployee')->insert(['id' => 'existing-employee', 'accountBookId' => 'company-own',
            'employeeNo' => 'EMP-1', 'fullName' => 'Existing', 'email' => 'employee@example.test', 'employmentStatus' => 'ACTIVE',
            'passportNumber' => 'A1234567', 'identityNumber' => 'ID123', 'taxNumber' => 'TIN123', 'updatedAt' => now()]);
        $this->post('/hr/employees/import', ['rows' => [
            ['employeeNo' => 'emp-1', 'fullName' => 'Another', 'email' => 'employee@example.test', 'employmentStatus' => 'Active',
                'citizenship' => 'MY', 'passportNumber' => 'a1234567', 'identityNumber' => 'id123', 'taxNumber' => 'tin123'],
        ]])->assertSessionHasErrors([
            'rows.0.employeeNo' => 'This employee ID already exists in your company.',
            'rows.0.passportNumber' => 'This passport number already exists in your company.',
            'rows.0.identityNumber' => 'This identity number already exists in your company.',
            'rows.0.taxNumber' => 'This tax number already exists in your company.',
        ]);
        $this->assertDatabaseCount('AtlasEmployee', 1);
    }

    public function test_enquiry_form_accepts_day_month_year_dates_and_rejects_iso_input(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries', [
            'customerName' => 'Dated Lead', 'travelers' => 1, 'status' => 'NEW',
            'requestedTravelDate' => '20/11/2026', 'followUpAt' => '05/11/2026 09:30',
        ])->assertRedirect('/modules/travel/enquiries');
        $this->assertDatabaseHas('TravelEnquiry', ['customerName' => 'Dated Lead', 'requestedTravelDate' => '2026-11-20']);
        $this->assertSame('2026-11-05 01:30:00', DB::table('TravelEnquiry')->where('customerName', 'Dated Lead')->value('followUpAt'));

        $enquiryId = DB::table('TravelEnquiry')->where('customerName', 'Dated Lead')->value('id');
        $this->actingAs($user)->put('/travel/enquiries/'.$enquiryId, [
            'customerName' => 'Dated Lead', 'travelers' => 1, 'status' => 'CONTACTED',
            'requestedTravelDate' => '21/11/2026', 'followUpAt' => '06/11/2026 10:15',
        ])->assertRedirect('/modules/travel/enquiries');
        $this->assertDatabaseHas('TravelEnquiry', ['id' => $enquiryId, 'requestedTravelDate' => '2026-11-21',
            'followUpAt' => '2026-11-06 02:15:00']);
        $this->actingAs($user)->get('/modules/travel/enquiries')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Modules/Resource')
                ->where('columns', fn ($columns): bool => $columns[4] === 'requestedTravelDate'
                    && $columns[5] === 'status' && ! $columns->contains('followUpAt')));

        $this->actingAs($user)->post('/travel/enquiries', [
            'customerName' => 'Wrong Date', 'travelers' => 1, 'status' => 'NEW',
            'requestedTravelDate' => '2026-11-20', 'followUpAt' => '2026-11-05 09:30',
        ])->assertSessionHasErrors(['requestedTravelDate', 'followUpAt']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Wrong Date']);
    }

    public function test_enquiry_import_saves_valid_rows_in_the_current_company(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'First Lead', 'travelers' => 2, 'status' => 'CONTACTED', 'email' => 'FIRST@EXAMPLE.TEST',
                'requestedTravelDate' => '20/11/2026', 'followUpAt' => '05/11/2026', 'assignedToEmail' => 'staff@example.test'],
            ['customerName' => 'Second Lead', 'travelers' => 1, 'status' => 'NEW'],
        ]])->assertRedirect('/modules/travel/enquiries')->assertSessionHas('success', '2 enquiries imported.');

        $first = DB::table('TravelEnquiry')->where('customerName', 'First Lead')->first();
        $second = DB::table('TravelEnquiry')->where('customerName', 'Second Lead')->first();
        $this->assertSame('company-own', $first->accountBookId);
        $this->assertSame('staff-own', $first->assignedToUserId);
        $this->assertSame('first@example.test', $first->email);
        $this->assertSame('CONTACTED', $first->status);
        $this->assertSame('2026-11-20', $first->requestedTravelDate);
        $this->assertSame('2026-11-05 01:00:00', $first->followUpAt);
        $this->assertSame(1, (int) $second->travelers);
        $this->assertSame('NEW', $second->status);
        $this->assertNotNull($second->followUpAt);
    }

    public function test_enquiry_import_rejects_the_entire_batch_when_a_row_fails_form_validation(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'Valid Lead', 'travelers' => 1, 'status' => 'NEW'],
            ['customerName' => 'Invalid Lead', 'travelers' => 201, 'email' => 'invalid-email', 'status' => 'UNKNOWN'],
            ['customerName' => ' ', 'travelers' => 1, 'status' => 'NEW', 'requestedTravelDate' => 'not-a-date'],
        ]])->assertSessionHasErrors(['rows.1.travelers', 'rows.1.email', 'rows.1.status', 'rows.2.customerName', 'rows.2.requestedTravelDate']);

        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Valid Lead']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Invalid Lead']);
    }

    public function test_enquiry_import_requires_the_columns_marked_with_an_asterisk(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'Incomplete Lead'],
        ]])->assertSessionHasErrors(['rows.0.travelers', 'rows.0.status']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Incomplete Lead']);
    }

    public function test_enquiry_import_rejects_duplicate_destination_date_and_email_or_phone(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'First Lead', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => 'Dubai', 'requestedTravelDate' => '20/11/2026',
                'email' => 'Guest@Example.Test', 'phone' => '+60 12-345 6789'],
            ['customerName' => 'Email Match', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => ' dubai ', 'requestedTravelDate' => '20/11/2026',
                'email' => 'guest@example.test', 'phone' => '60111111111'],
            ['customerName' => 'Phone Match', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => 'DUBAI', 'requestedTravelDate' => '20/11/2026',
                'email' => 'different@example.test', 'phone' => '60123456789'],
        ]])->assertSessionHasErrors([
            'rows.1.email' => 'Row 2: Duplicate enquiry: matches row 1 by destination, preferred travel date, and email.',
            'rows.2.phone' => 'Row 3: Duplicate enquiry: matches row 1 by destination, preferred travel date, and phone.',
        ]);

        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'First Lead']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Email Match']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Phone Match']);
    }

    public function test_enquiry_import_allows_same_contact_for_a_different_date_or_destination(): void
    {
        $user = $this->seedCompanies();

        $this->actingAs($user)->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'First Lead', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => 'Dubai', 'requestedTravelDate' => '20/11/2026',
                'email' => 'guest@example.test'],
            ['customerName' => 'Later Trip', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => 'Dubai', 'requestedTravelDate' => '21/11/2026',
                'email' => 'guest@example.test'],
            ['customerName' => 'Other Trip', 'travelers' => 1, 'status' => 'NEW', 'requestedDestination' => 'Tokyo', 'requestedTravelDate' => '20/11/2026',
                'email' => 'guest@example.test'],
        ]])->assertRedirect('/modules/travel/enquiries')->assertSessionHasNoErrors();

        $this->assertDatabaseHas('TravelEnquiry', ['customerName' => 'First Lead']);
        $this->assertDatabaseHas('TravelEnquiry', ['customerName' => 'Later Trip']);
        $this->assertDatabaseHas('TravelEnquiry', ['customerName' => 'Other Trip']);
    }

    public function test_enquiry_import_rejects_an_assignee_outside_the_company(): void
    {
        $user = $this->seedCompanies();
        DB::table('User')->where('id', $user->id)->update(['role' => 'ADMIN']);
        DB::table('User')->insert(['id' => '11111111-1111-4111-8111-111111111111', 'email' => 'other@example.test',
            'name' => 'Other', 'passwordHash' => 'unused', 'role' => 'ADMIN', 'accountBookId' => 'company-other', 'active' => true]);

        $this->actingAs(User::query()->findOrFail($user->id))->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'Wrong Assignee', 'travelers' => 1, 'status' => 'NEW', 'assignedToEmail' => 'other@example.test'],
        ]])->assertSessionHasErrors(['rows.0.assignedToEmail']);

        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Wrong Assignee']);
    }

    public function test_enquiry_import_reports_each_assignee_error_separately(): void
    {
        $user = $this->seedCompanies();
        DB::table('User')->where('id', $user->id)->update(['role' => 'ADMIN']);
        $rows = array_map(fn (int $index): array => ['customerName' => 'Lead '.$index, 'travelers' => 1, 'status' => 'NEW',
            'assignedToEmail' => 'missing@example.test'], range(1, 4));

        $this->actingAs(User::query()->findOrFail($user->id))
            ->from('/modules/travel/enquiries')
            ->post('/travel/enquiries/import', ['rows' => $rows])
            ->assertRedirect('/modules/travel/enquiries')
            ->assertSessionHasErrors(['rows.0.assignedToEmail', 'rows.1.assignedToEmail',
                'rows.2.assignedToEmail', 'rows.3.assignedToEmail']);
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Lead 1']);
    }

    public function test_enquiry_import_assigns_an_active_member_by_email_and_denies_viewers(): void
    {
        $user = $this->seedCompanies();
        DB::table('User')->where('id', $user->id)->update(['role' => 'ADMIN']);
        $memberId = '22222222-2222-4222-8222-222222222222';
        DB::table('User')->insert(['id' => $memberId, 'email' => 'member@example.test', 'name' => 'Member',
            'passwordHash' => 'unused', 'role' => 'CLERK', 'accountBookId' => 'company-other', 'active' => true]);
        DB::table('AtlasCompanyMembership')->insert(['id' => 'member-company-own', 'userId' => $memberId,
            'accountBookId' => 'company-own', 'role' => 'CLERK', 'active' => true]);

        $this->actingAs(User::query()->findOrFail($user->id))->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'Member Lead', 'travelers' => 1, 'status' => 'NEW', 'assignedToEmail' => 'MEMBER@EXAMPLE.TEST'],
        ]])->assertRedirect('/modules/travel/enquiries');
        $this->assertDatabaseHas('TravelEnquiry', ['customerName' => 'Member Lead', 'assignedToUserId' => $memberId]);

        DB::table('User')->where('id', $user->id)->update(['role' => 'VIEWER']);
        $this->actingAs(User::query()->findOrFail($user->id))->post('/travel/enquiries/import', ['rows' => [
            ['customerName' => 'Forbidden Lead', 'travelers' => 1, 'status' => 'NEW'],
        ]])->assertForbidden();
        $this->assertDatabaseMissing('TravelEnquiry', ['customerName' => 'Forbidden Lead']);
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

    public function test_package_required_errors_are_reported_for_each_field(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->from('/travel/packages/create')->post('/travel/packages', [])
            ->assertRedirect('/travel/packages/create')
            ->assertSessionHasErrors([
                'code' => 'Enter a package code.',
                'name' => 'Enter a package name.',
                'destination' => 'Enter a destination.',
                'listPrice' => 'Enter the regular price.',
                'durationDays', 'durationNights', 'commissionType', 'commissionValue', 'commissionUnit',
            ]);
        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_package_saves_a_regular_list_price_for_each_passenger_category(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData([
            'childWithBedListPrice' => 2800,
            'childWithoutBedListPrice' => 2300,
            'infantListPrice' => 500,
            'singleListPrice' => 4100,
        ]))->assertRedirect('/modules/travel/packages')->assertSessionHasNoErrors();

        $this->assertDatabaseHas('TravelPackage', [
            'code' => 'PKG-001', 'listPrice' => 3500, 'childWithBedListPrice' => 2800,
            'childWithoutBedListPrice' => 2300, 'infantListPrice' => 500, 'singleListPrice' => 4100,
            'created_by_id' => $user->id, 'created_at' => now()->toDateString(),
        ]);
        $packageId = DB::table('TravelPackage')->where('code', 'PKG-001')->value('id');
        $this->actingAs($user)->get('/travel/packages/'.$packageId.'/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('package.createdBy', $user->name)->where('package.created_at', now()->toDateString()));
        $this->actingAs($user)->get('/modules/travel/packages')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rows.data.0.createdBy', $user->name)->where('rows.data.0.created_at', now()->toDateString()));
        Schema::create('TravelPackageInvoiceComponent', function (Blueprint $table): void {
            $table->string('accountBookId');
            $table->string('packageId');
            $table->integer('sortOrder');
        });
        $this->actingAs($user)->get('/travel/packages/'.$packageId.'/details')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('package.createdBy', $user->name)->where('package.created_at', now()->toDateString()));
        $this->actingAs($user)->put('/travel/packages/'.$packageId, $this->packageData([
            'created_by_id' => 'someone-else', 'created_at' => '2000-01-01',
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('TravelPackage', ['id' => $packageId, 'created_by_id' => $user->id, 'created_at' => now()->toDateString()]);
    }

    public function test_package_import_saves_valid_rows_with_optional_price_defaults(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(),
            $this->packageData(['code' => ' pkg-002 ', 'name' => 'Tokyo holiday', 'destination' => 'Tokyo',
                'childWithBedListPrice' => 2800, 'region' => ' East Asia ']),
        ]])->assertRedirect('/modules/travel/packages')->assertSessionHas('success', '2 packages imported.');

        $this->assertDatabaseHas('TravelPackage', ['accountBookId' => 'company-own', 'code' => 'PKG-001',
            'childWithBedListPrice' => 3500, 'currency' => 'MYR', 'active' => true, 'created_by_id' => $user->id, 'created_at' => now()->toDateString()]);
        $this->assertDatabaseHas('TravelPackage', ['accountBookId' => 'company-own', 'code' => 'PKG-002',
            'childWithBedListPrice' => 2800, 'region' => 'East Asia']);
    }

    public function test_package_import_accepts_commission_labels_from_the_create_form(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(['commissionType' => 'Fixed amount', 'commissionUnit' => 'Per booking']),
            $this->packageData(['code' => 'PKG-002', 'name' => 'Tokyo holiday', 'commissionType' => ' Percentage ', 'commissionUnit' => ' Per traveller ']),
        ]])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('TravelPackage', ['code' => 'PKG-001', 'commissionType' => 'FIXED', 'commissionUnit' => 'PER_BOOKING']);
        $this->assertDatabaseHas('TravelPackage', ['code' => 'PKG-002', 'commissionType' => 'PERCENT', 'commissionUnit' => 'PER_TRAVELER']);
    }

    public function test_package_import_rejects_the_whole_batch_when_any_row_is_invalid(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(),
            $this->packageData(['code' => 'PKG-002', 'listPrice' => null, 'durationDays' => 0]),
            $this->packageData(['code' => 'PKG-003', 'defaultMinPax' => 10, 'defaultMaxPax' => 5]),
        ]])->assertSessionHasErrors(['rows.1.listPrice', 'rows.1.durationDays', 'rows.2.defaultMaxPax']);

        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_package_import_rejects_invalid_integer_and_decimal_columns(): void
    {
        $user = $this->seedPackageAdmin();

        $invalidNumbers = [
            'durationDays' => '2.5', 'durationNights' => 'three',
            'listPrice' => 'RM 100', 'childWithBedListPrice' => 'wrong',
            'childWithoutBedListPrice' => 'wrong', 'infantListPrice' => 'wrong',
            'singleListPrice' => 'wrong', 'promoPrice' => 'wrong',
            'defaultMinPax' => '1.5', 'defaultMaxPax' => 'many',
            'commissionValue' => 'ten',
        ];

        $response = $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(['code' => 'PKG-001', 'name' => 'Valid package', 'listPrice' => '125.50', 'commissionValue' => '5.5']),
            $this->packageData(['code' => 'PKG-002', 'name' => 'Invalid package', ...$invalidNumbers]),
        ]]);

        $response->assertSessionHasErrors(array_map(fn (string $field): string => 'rows.1.'.$field, array_keys($invalidNumbers)));
        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_package_import_rejects_a_repeated_code_in_the_file_and_an_existing_company_code(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(), $this->packageData(['code' => ' pkg-001 ']),
        ]])->assertSessionHasErrors([
            'rows.1.code' => 'Row 2: Package code is repeated in record 1.',
            'rows.1.name' => 'Row 2: Package name is repeated in record 1.',
        ]);
        $this->assertDatabaseCount('TravelPackage', 0);

        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $this->post('/travel/packages/import', ['rows' => [$this->packageData()]])
            ->assertSessionHasErrors(['rows.0.code']);
        $this->assertDatabaseCount('TravelPackage', 1);
    }

    public function test_package_import_rejects_a_repeated_name_ignoring_case_and_spacing(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages/import', ['rows' => [
            $this->packageData(),
            $this->packageData(['code' => 'PKG-002', 'name' => '  DUBAI   HOLIDAY  ']),
        ]])->assertSessionHasErrors(['rows.1.name' => 'Row 2: Package name is repeated in record 1.']);

        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_package_import_is_forbidden_to_a_clerk(): void
    {
        $user = $this->seedPackageAdmin();
        DB::table('User')->where('id', $user->id)->update(['role' => 'CLERK']);

        $this->actingAs(User::query()->findOrFail($user->id))
            ->post('/travel/packages/import', ['rows' => [$this->packageData()]])->assertForbidden();
        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_package_duplicate_code_shows_a_friendly_field_error(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();

        $this->from('/travel/packages/create')->post('/travel/packages', $this->packageData(['code' => ' pkg-001 ']))
            ->assertRedirect('/travel/packages/create')
            ->assertSessionHasErrors(['code' => 'This package code already exists in your company. Please choose a different code.']);
        $this->assertDatabaseCount('TravelPackage', 1);
    }

    public function test_package_code_can_be_reused_in_another_company(): void
    {
        $user = $this->seedPackageAdmin();
        DB::table('TravelPackage')->insert([
            'id' => 'other-package', 'accountBookId' => 'company-other', ...$this->packageData(),
            'currency' => 'MYR', 'active' => true, 'createdAt' => now(), 'updatedAt' => now(),
        ]);

        $this->actingAs($user)->post('/travel/packages', $this->packageData())
            ->assertRedirect('/modules/travel/packages')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('TravelPackage', 2);
    }

    public function test_package_edit_keeps_its_own_code_but_rejects_another_package_code(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $id = DB::table('TravelPackage')->value('id');

        $this->put('/travel/packages/'.$id, $this->packageData(['name' => 'Updated package']))
            ->assertSessionHasNoErrors()->assertRedirect('/modules/travel/packages');
        $this->post('/travel/packages', $this->packageData(['code' => 'PKG-002']))->assertSessionHasNoErrors();
        $this->put('/travel/packages/'.$id, $this->packageData(['code' => 'PKG-002']))
            ->assertSessionHasErrors('code');
        $this->assertDatabaseHas('TravelPackage', ['id' => $id, 'code' => 'PKG-001', 'name' => 'Updated package']);
    }

    public function test_package_numeric_errors_are_returned_on_the_correct_fields(): void
    {
        $user = $this->seedPackageAdmin();

        $this->actingAs($user)->post('/travel/packages', $this->packageData([
            'durationDays' => 0, 'durationNights' => -1, 'listPrice' => -1,
            'promoPrice' => -1, 'defaultMinPax' => 0, 'defaultMaxPax' => 10001, 'commissionValue' => -1,
        ]))->assertSessionHasErrors([
            'durationDays', 'durationNights', 'listPrice', 'promoPrice', 'defaultMinPax', 'defaultMaxPax', 'commissionValue',
        ]);
        $this->assertDatabaseCount('TravelPackage', 0);
    }

    public function test_new_itinerary_days_must_use_the_next_number_without_overwriting_existing_days(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $id = DB::table('TravelPackage')->value('id');
        $url = '/travel/packages/'.$id.'/itinerary';
        $data = ['dayNumber' => 1, 'title' => 'Arrival', 'description' => 'Arrive in Dubai.'];

        $this->post($url, $data)->assertSessionHasNoErrors();
        $this->post($url, [...$data, 'title' => 'Duplicate'])->assertSessionHasErrors('dayNumber');
        $this->assertDatabaseHas('TravelItineraryDay', ['dayNumber' => 1, 'title' => 'Arrival']);
        $this->post($url, [...$data, 'dayNumber' => 3])->assertSessionHasErrors('dayNumber');
        $this->post($url, [...$data, 'dayNumber' => 2])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('TravelItineraryDay', 2);
    }

    public function test_itinerary_edit_preserves_the_original_day_number(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $id = DB::table('TravelPackage')->value('id');
        $url = '/travel/packages/'.$id.'/itinerary';
        $data = ['dayNumber' => 1, 'title' => 'Arrival', 'description' => 'Arrive in Dubai.'];
        $this->post($url, $data)->assertSessionHasNoErrors();
        $dayId = DB::table('TravelItineraryDay')->value('id');

        $this->post($url, [...$data, 'dayId' => $dayId, 'title' => 'Updated arrival'])->assertSessionHasNoErrors();
        $this->post($url, [...$data, 'dayId' => $dayId, 'dayNumber' => 2])->assertSessionHasErrors('dayNumber');
        $this->assertDatabaseHas('TravelItineraryDay', ['id' => $dayId, 'dayNumber' => 1, 'title' => 'Updated arrival']);
        $this->assertDatabaseCount('TravelItineraryDay', 1);
    }

    public function test_itinerary_edit_cannot_target_a_day_from_another_package(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $id = DB::table('TravelPackage')->value('id');
        $data = ['dayNumber' => 1, 'title' => 'Arrival', 'description' => 'Arrive in Dubai.'];
        $this->post('/travel/packages/'.$id.'/itinerary', $data)->assertSessionHasNoErrors();
        $dayId = DB::table('TravelItineraryDay')->value('id');
        $this->post('/travel/packages', $this->packageData(['code' => 'PKG-002']))->assertSessionHasNoErrors();
        $otherId = DB::table('TravelPackage')->where('code', 'PKG-002')->value('id');

        $this->post('/travel/packages/'.$otherId.'/itinerary', [...$data, 'dayId' => $dayId])->assertNotFound();
        $this->assertDatabaseCount('TravelItineraryDay', 1);
    }

    public function test_departure_list_shows_linked_package_code_without_exposing_other_companies(): void
    {
        $user = $this->seedPackageAdmin();
        $this->actingAs($user)->post('/travel/packages', $this->packageData())->assertSessionHasNoErrors();
        $packageId = DB::table('TravelPackage')->value('id');
        DB::table('TravelPackage')->insert([
            'id' => 'foreign-package', 'accountBookId' => 'company-other', ...$this->packageData(['code' => 'PRIVATE']),
            'currency' => 'MYR', 'active' => true, 'createdAt' => now(), 'updatedAt' => now(),
        ]);
        Schema::create('TravelDeparture', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->timestamp('createdAt')->nullable();
            $table->timestamp('updatedAt')->nullable();
            $table->text('instructions')->nullable();
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('packageId');
            $table->date('departureDate');
            $table->date('returnDate');
            $table->integer('minimumPax');
            $table->integer('maximumPax')->nullable();
            $table->string('status');
        });
        $departureData = ['packageId' => $packageId, 'departureDate' => '2026-12-10', 'returnDate' => '2026-12-17',
            'minimumPax' => 1, 'status' => 'OPEN'];
        $this->post('/travel/departures', $departureData)->assertSessionHasNoErrors();
        $departure = DB::table('TravelDeparture')->first();
        $this->assertSame($user->id, $departure->created_by_id);
        $this->assertSame(now()->toDateString(), $departure->created_at);
        $this->get('/travel/departures/'.$departure->id.'/edit')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('departure.createdBy', $user->name));
        $this->put('/travel/departures/'.$departure->id, [...$departureData, 'created_by_id' => 'other', 'created_at' => '2000-01-01'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('TravelDeparture', ['id' => $departure->id, 'created_by_id' => $user->id, 'created_at' => $departure->created_at]);
        DB::table('TravelDeparture')->where('id', $departure->id)->delete();
        foreach ([['own', 'company-own', $packageId], ['mismatched', 'company-own', 'foreign-package'], ['foreign', 'company-other', 'foreign-package']] as [$id, $companyId, $linkedPackageId]) {
            DB::table('TravelDeparture')->insert([
                'id' => $id, 'accountBookId' => $companyId, 'packageId' => $linkedPackageId,
                'departureDate' => '2026-12-01', 'returnDate' => '2026-12-08', 'minimumPax' => 1, 'status' => 'OPEN',
            ]);
        }

        $this->get('/modules/travel/departures')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Modules/Resource')->where('columns.0', 'package')->where('rows.total', 2)
                ->where('rows.data', function ($data): bool {
                    $rows = collect($data)->keyBy('id');

                    return $rows['own']['package'] === 'PKG-001'
                        && $rows['mismatched']['package'] === null
                        && ! $rows->has('foreign');
                }));
    }

    /** @return array<string, mixed> */
    private function packageData(array $overrides = []): array
    {
        return array_replace([
            'code' => 'PKG-001', 'name' => 'Dubai holiday', 'destination' => 'Dubai',
            'durationDays' => 8, 'durationNights' => 7, 'listPrice' => 3500,
            'commissionType' => 'PERCENT', 'commissionValue' => 0, 'commissionUnit' => 'PER_TRAVELER',
        ], $overrides);
    }

    private function seedPackageAdmin(): User
    {
        $user = $this->seedCompanies();
        DB::table('User')->where('id', $user->id)->update(['role' => 'ADMIN']);
        $user->refresh();

        Schema::create('TravelPackage', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            foreach (['code', 'name', 'destination', 'currency', 'commissionType', 'commissionUnit'] as $column) {
                $table->string($column);
            }
            $table->string('region')->nullable();
            $table->integer('durationDays');
            $table->integer('durationNights');
            $table->decimal('listPrice', 14, 2);
            $table->decimal('childWithBedListPrice', 14, 2)->nullable();
            $table->decimal('childWithoutBedListPrice', 14, 2)->nullable();
            $table->decimal('infantListPrice', 14, 2)->nullable();
            $table->decimal('singleListPrice', 14, 2)->nullable();
            $table->decimal('promoPrice', 14, 2)->nullable();
            $table->integer('defaultMinPax')->nullable();
            $table->integer('defaultMaxPax')->nullable();
            $table->decimal('commissionValue', 14, 4);
            $table->boolean('active');
            $table->timestamp('createdAt');
            $table->timestamp('updatedAt');
            $table->unique(['accountBookId', 'code']);
        });

        Schema::create('TravelItineraryDay', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('packageId');
            $table->integer('dayNumber');
            $table->string('title');
            $table->text('description');
            $table->string('meals')->nullable();
            $table->timestamp('createdAt');
            $table->timestamp('updatedAt');
            $table->unique(['packageId', 'dayNumber']);
        });

        return $user;
    }

    private function seedEmployeeAdmin(): User
    {
        $user = $this->seedCompanies();
        DB::table('User')->where('id', $user->id)->update(['role' => 'ADMIN']);
        $user->refresh();

        Schema::table('AtlasEmployee', function (Blueprint $table): void {
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
            $table->string('employeeNo')->nullable();
            $table->string('branchId')->nullable();
            $table->date('startDate')->nullable();
            $table->date('endDate')->nullable();
            $table->string('department')->nullable();
            $table->string('jobTitle')->nullable();
            $table->string('managerUserId')->nullable();
            $table->decimal('basicSalary', 18, 2)->nullable();
            $table->decimal('fixedAllowance', 18, 2)->nullable();
            foreach (['identityNumber', 'taxNumber', 'epfNumber', 'socsoNumber', 'eisNumber', 'countryCode', 'citizenship', 'oldIdentityNumber', 'passportNumber'] as $column) {
                $table->string($column)->nullable();
            }
            $table->date('dateOfBirth')->nullable();
            $table->timestamp('createdAt')->nullable();
            $table->timestamp('updatedAt')->nullable();
        });
        Schema::create('AtlasBranch', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('code');
            $table->string('name');
            $table->boolean('active');
            $table->boolean('isHeadOffice');
        });
        Schema::create('AtlasHrAttendance', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('employeeId');
            $table->timestamp('clockIn');
            $table->timestamp('clockOut')->nullable();
        });
        DB::table('AtlasBranch')->insert(['id' => 'branch-own', 'accountBookId' => 'company-own',
            'code' => 'HQ', 'name' => 'Main Branch', 'active' => true, 'isHeadOffice' => true]);

        return $user;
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
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('userId')->nullable();
            $table->string('fullName');
            $table->string('email')->nullable();
            $table->string('employmentStatus');
        });
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->text('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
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
            $table->text('created_by_id')->nullable();
            $table->date('created_at')->nullable();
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
