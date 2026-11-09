<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Policies\AtlasAccessPolicy;
use Database\Seeders\PermissionCatalogueSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\AgencyContextTestCase;

class RolePermissionTest extends AgencyContextTestCase
{
    private function role(string $agency, string $name = 'ADMIN'): Role
    {
        return Role::query()->where('accountBookId', $this->agencies->id($agency))->where('name', $name)->sole();
    }

    public function test_roles_have_memberships_and_memberships_resolve_their_role_and_user(): void
    {
        $role = $this->role('agency-a');
        $this->assertCount(2, $role->users);
        foreach ($role->users as $membership) {
            $this->assertSame($role->id, $membership->assignedRole->id);
            $this->assertSame($role->accountBookId, $membership->accountBookId);
            $this->assertSame($membership->userId, $membership->user->id);
        }
    }

    public function test_permissions_can_be_shared_between_roles_inside_one_agency(): void
    {
        $role = Role::factory()->create(['accountBookId' => $this->agencies->id('agency-a')]);
        $permission = Permission::query()->where('accountBookId', $role->accountBookId)->where('name', 'dashboard.view')->sole();
        $role->permissions()->attach($permission);
        $this->assertTrue($role->hasPermission('dashboard.view'));
        $this->assertTrue($permission->roles()->whereKey($role->id)->exists());
        $this->assertSame($role->accountBookId, $role->permissions()->first()->pivot->accountBookId);
        $this->assertNotNull($role->permissions()->first()->pivot->created_at);
    }

    public function test_permissions_follow_membership_and_deny_inactive_users_and_memberships(): void
    {
        $user = $this->agencies->user('shared-user');
        $company = $this->agencies->id('agency-a');
        $this->assertTrue($user->hasPermission('users.users.manage', $company));
        $this->assertFalse($user->hasPermission('unknown.permission', $company));
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('shared-a'))->update(['active' => false]);
        $this->assertFalse($user->hasPermission('users.users.manage', $company));
        $this->assertFalse($user->hasPermission('travel.packages.view', $this->agencies->id('agency-b')));
        $this->assertTrue($this->agencies->user('user-b')->hasPermission('travel.packages.view', $this->agencies->id('agency-b')));
        DB::table('User')->where('id', $user->id)->update(['active' => false]);
        $this->assertFalse($user->hasPermission('travel.packages.view', $this->agencies->id('agency-b')));
    }

    public function test_catalogue_refresh_is_idempotent_and_preserves_custom_permissions_roles_and_assignments(): void
    {
        $company = $this->agencies->id('agency-a');
        $custom = Role::factory()->create(['accountBookId' => $company, 'name' => 'CUSTOM']);
        $permission = Permission::factory()->create(['accountBookId' => $company, 'name' => 'obsolete.but.assigned']);
        $custom->permissions()->attach($permission);
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('shared-a'))->update(['role_id' => $custom->id]);
        $this->seed(RolePermissionSeeder::class);
        $counts = [Role::query()->count(), Permission::query()->count(), DB::table('permission_role')->count()];
        $this->seed(PermissionCatalogueSeeder::class);
        $this->assertSame($counts, [Role::query()->count(), Permission::query()->count(), DB::table('permission_role')->count()]);
        $this->assertDatabaseHas('roles', ['id' => $custom->id, 'accountBookId' => $company]);
        $this->assertDatabaseHas('permissions', ['id' => $permission->id, 'name' => 'obsolete.but.assigned']);
        $this->assertDatabaseHas('permission_role', ['role_id' => $custom->id, 'permission_id' => $permission->id]);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => $this->agencies->id('shared-a'), 'role_id' => $custom->id]);
    }

    public function test_new_department_catalogue_roles_are_owned_and_do_not_receive_other_modules(): void
    {
        $this->seed(RolePermissionSeeder::class);
        foreach (['HR' => 'hr', 'ACCOUNTANT' => 'finance'] as $name => $module) {
            $role = $this->role('agency-a', $name);
            $this->assertTrue($role->hasPermission($module.'.view'));
            $this->assertFalse($role->hasPermission('users.users.manage'));
            $this->assertSame(0, $role->permissions()->where('permissions.accountBookId', '!=', $role->accountBookId)->count());
        }
    }

    public function test_gate_permissions_use_the_selected_membership_not_the_global_role(): void
    {
        $permission = Permission::factory()->create(['accountBookId' => $this->agencies->id('agency-a'), 'name' => 'view-financial-ledger']);
        $this->role('agency-a')->permissions()->attach($permission);
        $user = $this->agencies->user('shared-user');
        $this->contextFor('shared-user', 'agency-a');
        $this->assertTrue(app(AtlasAccessPolicy::class)->allows($user, 'view-financial-ledger'));
        $this->contextFor('shared-user', 'agency-b');
        $this->assertFalse(app(AtlasAccessPolicy::class)->allows($user, 'view-financial-ledger'));
    }

    public function test_duplicate_role_permission_assignments_are_rejected(): void
    {
        $role = $this->role('agency-a');
        $permission = $role->permissions()->firstOrFail();
        $this->expectException(QueryException::class);
        $role->permissions()->attach($permission);
    }

    public function test_assigned_roles_cannot_be_deleted_by_database_constraints(): void
    {
        $this->expectException(QueryException::class);
        $this->role('agency-b', 'TICKETING')->delete();
    }
}
