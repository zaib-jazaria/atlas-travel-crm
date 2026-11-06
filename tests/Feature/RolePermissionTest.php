<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Policies\AtlasAccessPolicy;
use App\Support\AccessPermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RolePermissionTest extends TestCase
{
    private Migration $rolesMigration;

    private Migration $userRoleMigration;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('User', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('email');
            $table->string('role');
            $table->boolean('active')->default(true);
            $table->string('accountBookId')->default('company');
            $table->timestamp('createdAt')->nullable();
            $table->timestamp('updatedAt')->nullable();
        });
        Schema::create('AtlasCompanyMembership', function (Blueprint $table): void {
            $table->string('userId');
            $table->string('accountBookId');
            $table->string('role');
            $table->boolean('active')->default(true);
        });
        $this->rolesMigration = require database_path('migrations/2026_10_22_181137_create_roles_and_permissions_tables.php');
        $this->userRoleMigration = require database_path('migrations/2026_10_22_181139_add_role_id_to_user_table.php');
        $this->rolesMigration->up();
        $this->userRoleMigration->up();
        (require database_path('migrations/2026_10_22_182420_add_access_profile_to_roles_table.php'))->up();
        (require database_path('migrations/2026_10_22_185641_remove_access_profile_from_roles_table.php'))->up();
    }

    public function test_roles_have_many_users_and_users_belong_to_one_role(): void
    {
        $role = Role::factory()->create();
        $this->insertUser('one', 'ADMIN', $role->id);
        $this->insertUser('two', 'ADMIN', $role->id);
        $user = User::query()->findOrFail('one');

        $this->assertTrue($user->assignedRole->is($role));
        $this->assertCount(2, $role->users);
        $replacement = Role::factory()->create();
        $user->assignedRole()->associate($replacement);
        $user->save();
        $this->assertTrue($user->fresh()->assignedRole->is($replacement));
        $this->assertSame(1, $role->users()->count());
        $this->assertSame(1, $replacement->users()->count());
    }

    public function test_permissions_can_be_shared_between_roles(): void
    {
        $roles = Role::factory()->count(2)->create();
        $permissions = Permission::factory()->count(2)->create();
        $roles[0]->permissions()->attach($permissions->modelKeys());
        $roles[1]->permissions()->attach($permissions[0]->id);

        $this->assertCount(2, $roles[0]->permissions);
        $this->assertCount(2, $permissions[0]->roles);
        $this->assertNotNull($roles[0]->permissions()->first()->pivot->created_at);
    }

    public function test_user_permissions_follow_role_and_deny_unassigned_or_inactive_users(): void
    {
        $role = Role::factory()->create();
        $permission = Permission::factory()->create(['name' => 'view-financial-ledger']);
        $role->permissions()->attach($permission);
        $this->insertUser('assigned', 'ADMIN', $role->id);
        $this->insertUser('unassigned', 'ADMIN');
        $user = User::query()->findOrFail('assigned');

        $this->assertTrue($user->hasPermission('view-financial-ledger'));
        $this->assertFalse($user->hasPermission('unknown-permission'));
        $this->assertFalse(User::query()->findOrFail('unassigned')->hasPermission('view-financial-ledger'));
        $role->permissions()->detach($permission);
        $this->assertFalse($user->hasPermission('view-financial-ledger'));
        $role->permissions()->attach($permission);
        $user->active = false;
        $this->assertFalse($user->hasPermission('view-financial-ledger'));
    }

    public function test_seeder_consolidates_legacy_roles_and_removes_obsolete_permissions(): void
    {
        $this->insertUser('admin', 'ADMIN');
        $this->insertUser('clerk', 'CLERK');
        $ownerRole = Role::factory()->create(['name' => 'OWNER']);
        $this->insertUser('owner', 'OWNER', $ownerRole->id);
        $customRole = Role::factory()->create();
        $this->insertUser('custom', 'ADMIN', $customRole->id);
        $obsoletePermission = Permission::factory()->create(['name' => 'obsolete.permission']);
        $customRole->permissions()->attach($obsoletePermission);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $this->assertDatabaseCount('roles', 4);
        $this->assertDatabaseCount('permissions', count(AccessPermissions::all()));
        $this->assertDatabaseCount('permission_role', array_sum(array_map(fn (string $profile): int => count(AccessPermissions::forProfile($profile)), array_keys(AccessPermissions::roles()))));
        $admin = User::query()->findOrFail('admin');
        $clerk = User::query()->findOrFail('clerk');
        $this->assertSame('ADMIN', $admin->assignedRole->name);
        $this->assertSame('TICKETING', $clerk->assignedRole->name);
        $this->assertSame('ADMIN', User::query()->findOrFail('owner')->assignedRole->name);
        $this->assertDatabaseMissing('roles', ['name' => 'OWNER']);
        $this->assertTrue($admin->hasPermission('override-commission'));
        $this->assertFalse($clerk->hasPermission('view-financial-ledger'));
        $this->assertSame('TICKETING', User::query()->findOrFail('custom')->assignedRole->name);
        $this->assertDatabaseMissing('roles', ['id' => $customRole->id]);
        $this->assertDatabaseMissing('permissions', ['name' => 'obsolete.permission']);
    }

    public function test_catalogue_refresh_preserves_custom_grants_and_carries_over_existing_delete_access_once(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $delete = Permission::query()->where('name', 'travel.enquiries.delete')->sole();
        $delete->delete();
        $custom = Role::factory()->create();
        $manage = Permission::query()->where('name', 'travel.enquiries.manage')->sole();
        $customPermission = Permission::factory()->create(['name' => 'custom.access']);
        $custom->permissions()->attach([$manage->id, $customPermission->id]);
        Permission::factory()->create(['name' => 'users.view']);
        Permission::factory()->create(['name' => 'users.manage']);

        $this->seed(RolePermissionSeeder::class);

        $this->assertDatabaseMissing('permissions', ['name' => 'users.view']);
        $this->assertDatabaseMissing('permissions', ['name' => 'users.manage']);
        $this->assertEqualsCanonicalizing(['travel.enquiries.manage', 'travel.enquiries.delete', 'custom.access'], $custom->permissions()->pluck('name')->all());
        $this->assertSame(Permission::query()->count(), Role::query()->where('name', 'ADMIN')->sole()->permissions()->count());

        $custom->permissions()->detach(Permission::query()->where('name', 'travel.enquiries.delete')->sole());
        $this->seed(RolePermissionSeeder::class);
        $this->assertEqualsCanonicalizing(['travel.enquiries.manage', 'custom.access'], $custom->permissions()->pluck('name')->all());
    }

    public function test_department_roles_have_only_their_own_module_permissions(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->assertEqualsCanonicalizing(['ADMIN', 'TICKETING', 'ACCOUNTANT', 'HR'], Role::query()->pluck('name')->all());
        foreach (['TICKETING' => 'travel', 'ACCOUNTANT' => 'finance', 'HR' => 'hr'] as $name => $module) {
            $role = Role::query()->where('name', $name)->sole();
            $this->assertTrue($role->hasPermission($module.'.view'));
            $this->assertTrue($role->hasPermission($module.'.manage'));
            foreach (array_diff(['travel', 'finance', 'hr', 'users', 'settings', 'marketing'], [$module]) as $otherModule) {
                $this->assertFalse($role->permissions()->whereLike('name', $otherModule.'.%')->exists());
            }
        }
        $this->assertDatabaseMissing('permissions', ['name' => 'settings.team.view']);
    }

    public function test_existing_gate_permissions_follow_database_grants_and_company_membership(): void
    {
        $this->insertUser('admin', 'ADMIN');
        $this->seed(RolePermissionSeeder::class);
        $user = User::query()->findOrFail('admin');
        request()->setLaravelSession(app('session.store'));
        $policy = app(AtlasAccessPolicy::class);
        $this->assertTrue($policy->allows($user, 'view-financial-ledger'));
        $permission = Permission::query()->where('name', 'view-financial-ledger')->sole();
        $user->assignedRole->permissions()->detach($permission);
        $this->assertFalse($policy->allows($user, 'view-financial-ledger'));

        DB::table('AtlasCompanyMembership')->insert(['userId' => 'admin', 'accountBookId' => 'other', 'role' => 'VIEWER']);
        session()->put('atlas_account_book_id', 'other');
        $this->assertFalse($policy->allows($user, 'view-financial-ledger'));
        $this->assertTrue($policy->allows($user, 'use-assistant'));
        session()->put('atlas_account_book_id', 'unassigned-company');
        $this->assertFalse($policy->allows($user, 'use-assistant'));
    }

    public function test_duplicate_role_permission_assignments_are_rejected(): void
    {
        $role = Role::factory()->create();
        $permission = Permission::factory()->create();
        $role->permissions()->attach($permission);

        $this->expectException(QueryException::class);
        $role->permissions()->attach($permission);
    }

    public function test_assigned_roles_cannot_be_deleted(): void
    {
        $role = Role::factory()->create();
        $this->insertUser('assigned', 'ADMIN', $role->id);

        $this->expectException(QueryException::class);
        $role->delete();
    }

    public function test_deleting_a_permission_removes_only_its_role_links(): void
    {
        $role = Role::factory()->create();
        $permissions = Permission::factory()->count(2)->create();
        $role->permissions()->attach($permissions->modelKeys());
        $permissions[0]->delete();

        $this->assertDatabaseCount('permission_role', 1);
        $this->assertDatabaseCount('roles', 1);
        $this->assertDatabaseCount('permissions', 1);
    }

    public function test_migrations_can_roll_back_without_deleting_legacy_users(): void
    {
        $this->insertUser('existing', 'ADMIN');
        $this->seed(RolePermissionSeeder::class);
        $this->userRoleMigration->down();
        $this->rolesMigration->down();

        $this->assertFalse(Schema::hasColumn('User', 'role_id'));
        $this->assertFalse(Schema::hasTable('roles'));
        $this->assertDatabaseHas('User', ['id' => 'existing', 'role' => 'ADMIN']);
        $this->userRoleMigration = require database_path('migrations/2026_10_22_181139_add_role_id_to_user_table.php');
        $this->rolesMigration->up();
        $this->userRoleMigration->up();
        (require database_path('migrations/2026_10_22_182420_add_access_profile_to_roles_table.php'))->up();
        (require database_path('migrations/2026_10_22_185641_remove_access_profile_from_roles_table.php'))->up();
        $this->seed(RolePermissionSeeder::class);
        $this->assertSame('ADMIN', User::query()->findOrFail('existing')->assignedRole->name);
    }

    private function insertUser(string $id, string $role, ?int $roleId = null): void
    {
        DB::table('User')->insert(['id' => $id, 'name' => $id, 'email' => $id.'@example.test', 'role' => $role, 'role_id' => $roleId]);
    }
}
