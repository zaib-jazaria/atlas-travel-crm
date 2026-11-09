<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\LegacyAgencyFixture;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('AccountBook', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('code');
            $table->string('baseCurrency');
            $table->boolean('active')->default(true);
        });
        Schema::create('User', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('passwordHash');
            $table->string('role');
            $table->string('accountBookId');
            foreach (['staffId', 'whatsappNumber', 'photoData', 'photoMimeType'] as $field) {
                $table->text($field)->nullable();
            }
            $table->boolean('active')->default(true);
            $table->timestamp('createdAt')->nullable();
            $table->timestamp('updatedAt')->nullable();
        });
        Schema::create('AtlasCompanyMembership', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('userId');
            $table->string('accountBookId');
            $table->string('role');
            $table->boolean('active')->default(true);
            $table->timestamp('createdAt')->nullable();
        });
        Schema::create('AtlasEmployee', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('userId')->nullable();
            $table->string('fullName');
            $table->string('employmentStatus');
            foreach (['employeeNo', 'email', 'department', 'jobTitle', 'branchId', 'managerUserId', 'startDate', 'endDate', 'basicSalary', 'fixedAllowance',
                'identityNumber', 'oldIdentityNumber', 'passportNumber', 'taxNumber', 'epfNumber', 'socsoNumber', 'eisNumber', 'citizenship', 'countryCode', 'dateOfBirth'] as $field) {
                $table->string($field)->nullable();
            }
            $table->timestamp('updatedAt')->nullable();
        });
        Schema::create('TravelCompanyProfile', function (Blueprint $table): void {
            $table->string('accountBookId');
            $table->text('logoData')->nullable();
            $table->string('logoMimeType')->nullable();
        });
        Schema::create('AtlasHrAttendance', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('accountBookId');
            $table->string('employeeId');
            $table->timestamp('clockIn')->nullable();
            $table->timestamp('clockOut')->nullable();
        });
        foreach (['2026_10_22_181137_create_roles_and_permissions_tables.php', '2026_10_22_181139_add_role_id_to_user_table.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        DB::table('AccountBook')->insert([
            ['id' => 'company', 'name' => 'My Company', 'code' => 'MY', 'baseCurrency' => 'MYR'],
            ['id' => 'other-company', 'name' => 'Other Company', 'code' => 'OTHER', 'baseCurrency' => 'MYR'],
        ]);
        DB::table('User')->insert(['id' => 'self', 'name' => 'My Name', 'email' => 'self@example.test',
            'passwordHash' => Hash::make('ExistingPassword123!'), 'role' => 'CLERK', 'accountBookId' => 'company']);
        LegacyAgencyFixture::schema();
        $this->seed(RolePermissionSeeder::class);
        LegacyAgencyFixture::memberships();
        DB::table('AtlasEmployee')->insert(['id' => 'my-employee', 'accountBookId' => 'company', 'userId' => 'self',
            'fullName' => 'My Name', 'email' => 'self@example.test', 'employmentStatus' => 'ACTIVE', 'employeeNo' => 'EMP-1',
            'department' => 'Sales', 'jobTitle' => 'Agent', 'basicSalary' => '2500.00', 'citizenship' => 'MY']);
        LegacyAgencyFixture::memberships();
        $this->actingAs(User::query()->findOrFail('self'));
    }

    public function test_every_role_can_view_and_update_its_own_profile_without_module_permissions(): void
    {
        $custom = Role::factory()->state(['accountBookId' => 'company'])->create();
        foreach (Role::query()->where('accountBookId', 'company')->get()->push($custom)->unique('id') as $role) {
            $role->permissions()->detach();
            DB::table('AtlasCompanyMembership')->where('userId', 'self')->where('accountBookId', 'company')->update(['role_id' => $role->id]);
            LegacyAgencyFixture::memberships();
            $this->actingAs(User::query()->findOrFail('self'))->get('/profile')->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('Profile')
                    ->where('profile.email', 'self@example.test')->where('employment.employeeNo', 'EMP-1')->missing('profile.passwordHash'));
            $this->put('/profile', ['name' => 'My Name', 'email' => 'self@example.test', 'citizenship' => 'MY'])->assertSessionHasNoErrors()->assertRedirect('/profile');
        }
    }

    public function test_profile_updates_only_own_user_and_current_company_employee_and_preserves_access_and_pay(): void
    {
        DB::table('AtlasEmployee')->insert(['id' => 'other-employee', 'accountBookId' => 'other-company', 'userId' => 'self',
            'fullName' => 'Other Record', 'email' => 'other@example.test', 'employmentStatus' => 'ACTIVE']);
        $user = User::query()->findOrFail('self');
        $originalHash = $user->passwordHash;
        $this->put('/profile', ['name' => ' Updated Name ', 'email' => 'self@example.test',
            'dateOfBirth' => '1994-06-15', 'citizenship' => 'pk', 'passportNumber' => 'ABC123', 'taxNumber' => 'TAX123'])
            ->assertSessionHasNoErrors()->assertRedirect('/profile');
        $this->assertDatabaseHas('User', ['id' => 'self', 'name' => 'Updated Name', 'email' => 'self@example.test', 'active' => true, 'role_id' => $user->role_id]);
        $this->assertSame($originalHash, $user->fresh()->passwordHash);
        $this->assertDatabaseHas('AtlasEmployee', ['id' => 'my-employee', 'fullName' => 'Updated Name', 'email' => 'self@example.test',
            'citizenship' => 'PK', 'passportNumber' => 'ABC123', 'dateOfBirth' => '1994-06-15', 'basicSalary' => '2500.00']);
        $this->assertDatabaseHas('AtlasEmployee', ['id' => 'other-employee', 'fullName' => 'Other Record', 'email' => 'other@example.test']);
    }

    public function test_profile_cannot_change_password_permissions_employment_or_another_user(): void
    {
        $this->put('/profile', ['name' => 'Hacked', 'email' => 'hacked@example.test', 'password' => 'DifferentPassword123!',
            'role' => 'ADMIN', 'role_id' => 1, 'userId' => 'someone-else', 'employeeNo' => 'NEW', 'active' => false,
            'employmentStatus' => 'TERMINATED', 'basicSalary' => 99999])->assertSessionHasErrors(['password', 'role', 'role_id', 'userId', 'employeeNo', 'active', 'employmentStatus', 'basicSalary']);
        $this->assertDatabaseHas('User', ['id' => 'self', 'name' => 'My Name', 'active' => true]);
        $this->assertDatabaseHas('AtlasEmployee', ['id' => 'my-employee', 'employmentStatus' => 'ACTIVE', 'basicSalary' => '2500.00']);
    }

    public function test_profile_rejects_email_changes_and_invalid_details_without_partial_updates(): void
    {
        DB::table('User')->insert(['id' => 'other', 'name' => 'Other User', 'email' => 'other@example.test', 'passwordHash' => 'unused', 'role' => 'CLERK', 'accountBookId' => 'company']);
        $this->put('/profile', ['name' => 'Changed', 'email' => ' OTHER@example.test '])->assertSessionHasErrors('email');
        DB::table('AtlasEmployee')->insert(['id' => 'another-employee', 'accountBookId' => 'company', 'fullName' => 'Another', 'email' => 'employee@example.test', 'employmentStatus' => 'ACTIVE']);
        $this->put('/profile', ['name' => 'Changed', 'email' => 'EMPLOYEE@example.test'])->assertSessionHasErrors('email');
        $this->put('/profile', ['name' => '', 'email' => 'invalid', 'dateOfBirth' => now()->addDay()->toDateString(), 'citizenship' => ''])->assertSessionHasErrors(['name', 'email', 'dateOfBirth', 'citizenship']);
        $this->assertDatabaseHas('User', ['id' => 'self', 'name' => 'My Name', 'email' => 'self@example.test']);
        $this->assertDatabaseHas('AtlasEmployee', ['id' => 'my-employee', 'email' => 'self@example.test']);
    }

    public function test_unlinked_users_can_update_their_profile_and_guests_cannot_access_it(): void
    {
        DB::table('AtlasEmployee')->where('id', 'my-employee')->update(['userId' => null]);
        $this->get('/profile')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('personal', null)->where('employment', null));
        $this->put('/profile', ['name' => 'Unlinked User'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('AtlasEmployee', ['id' => 'my-employee', 'fullName' => 'My Name']);
        $this->app['auth']->guard()->logout();
        $this->get('/profile')->assertRedirect('/login');
        $this->put('/profile', ['name' => 'Guest', 'email' => 'guest@example.test'])->assertRedirect('/login');
    }

    public function test_profile_does_not_expose_or_update_whatsapp_number(): void
    {
        DB::table('User')->where('id', 'self')->update(['whatsappNumber' => '+60111111111']);
        LegacyAgencyFixture::memberships();
        $this->actingAs(User::query()->findOrFail('self'))->get('/profile')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('profile.whatsappNumber'));
        $this->put('/profile', ['name' => 'My Name', 'whatsappNumber' => '+60222222222'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('User', ['id' => 'self', 'whatsappNumber' => '+60111111111']);
    }

    public function test_profile_updates_cannot_grant_platform_owner_access(): void
    {
        $this->put('/profile', ['name' => 'My Name', 'is_platform_owner' => true])->assertSessionHasNoErrors();
        $this->assertFalse(User::query()->findOrFail('self')->is_platform_owner);
        $this->get('/platform')->assertRedirect('/platform/login');
    }

    public function test_profile_photo_can_be_uploaded_and_removed(): void
    {
        $photo = UploadedFile::fake()->createWithContent('avatar.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a5GkAAAAASUVORK5CYII='));
        $this->post('/profile', ['_method' => 'put', 'name' => 'My Name', 'email' => 'self@example.test', 'photo' => $photo])->assertSessionHasNoErrors();
        $user = User::query()->findOrFail('self');
        $this->assertNotEmpty($user->photoData);
        $this->assertSame('image/png', $user->photoMimeType);
        $this->put('/profile', ['name' => 'My Name', 'email' => 'self@example.test', 'removePhoto' => true])->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->photoData);
    }
}
