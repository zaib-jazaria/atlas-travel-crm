<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Services\Auth\AgencyAccess;
use App\Services\Auth\PlatformOwnerAccessService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AgencyContextTestCase;

class AgencyRolePermissionTest extends AgencyContextTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->agencies->user('user-a'))->withSession(['atlas_account_book_id' => $this->agencies->id('agency-a')]);
    }

    private function role(string $agency, string $name = 'ADMIN'): Role
    {
        return Role::query()->where('accountBookId', $this->agencies->id($agency))->where('name', $name)->sole();
    }

    private function permission(string $agency, string $name = 'travel.packages.view'): int
    {
        return DB::table('permissions')->where('accountBookId', $this->agencies->id($agency))->where('name', $name)->value('id');
    }

    public function test_lists_and_form_choices_are_agency_scoped_in_both_directions(): void
    {
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-b'))->update(['role_id' => $this->role('agency-b')->id]);
        foreach (['agency-a' => 'user-a', 'agency-b' => 'user-b'] as $agency => $user) {
            $this->actingAs($this->agencies->user($user))->withSession(['atlas_account_book_id' => $this->agencies->id($agency)]);
            $this->get('/users/roles')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('records.data', 2)
                ->where('records.data.0.accountBookId', $this->agencies->id($agency)));
            $this->get('/users/permissions')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('records.data', 10)
                ->where('records.data.0.accountBookId', $this->agencies->id($agency)));
            $this->get('/users/roles/create')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('permissions', 10));
            $this->get('/users/permissions/create')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('roles', 2));
        }
    }

    public function test_foreign_role_and_permission_ids_cannot_be_viewed_updated_or_deleted(): void
    {
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-b'))->update(['role_id' => $this->role('agency-b')->id]);
        foreach (['agency-a' => ['user-a', 'agency-b'], 'agency-b' => ['user-b', 'agency-a']] as $agency => [$user, $foreign]) {
            $this->actingAs($this->agencies->user($user))->withSession(['atlas_account_book_id' => $this->agencies->id($agency)]);
            foreach (['roles' => $this->role($foreign)->id, 'permissions' => $this->permission($foreign)] as $section => $id) {
                $this->get('/users/'.$section.'/'.$id.'/edit')->assertNotFound();
                $this->put('/users/'.$section.'/'.$id, ['name' => 'changed'])->assertNotFound();
                $this->delete('/users/'.$section.'/'.$id)->assertNotFound();
            }
        }
    }

    public function test_role_and_permission_names_can_repeat_but_assignments_cannot_cross_agencies(): void
    {
        foreach (['agency-a' => ['user-a', 'agency-b'], 'agency-b' => ['user-b', 'agency-a']] as $agency => [$user, $foreign]) {
            if ($agency === 'agency-b') {
                DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-b'))->update(['role_id' => $this->role('agency-b')->id]);
            }
            $this->actingAs($this->agencies->user($user))->withSession(['atlas_account_book_id' => $this->agencies->id($agency)]);
            $this->post('/users/roles', ['name' => 'SALES', 'display_name' => 'Sales', 'permission_ids' => [$this->permission($agency)]])->assertSessionHasNoErrors();
            $this->post('/users/permissions', ['name' => 'custom.agency', 'display_name' => 'Agency permission', 'role_ids' => []])->assertSessionHasNoErrors();
            $this->post('/users/roles', ['name' => 'INVALID', 'display_name' => 'Invalid', 'permission_ids' => [$this->permission($foreign)]])->assertSessionHasErrors('permission_ids.0');
            $this->post('/users/permissions', ['name' => 'invalid.agency', 'display_name' => 'Invalid', 'role_ids' => [$this->role($foreign)->id]])->assertSessionHasErrors('role_ids.0');
            $this->assertDatabaseMissing('roles', ['accountBookId' => $this->agencies->id($agency), 'name' => 'INVALID']);
        }
        $this->assertSame(2, DB::table('roles')->where('name', 'SALES')->count());
        $this->assertSame(2, DB::table('permissions')->where('name', 'custom.agency')->count());
    }

    public function test_own_roles_permissions_and_pivot_assignments_can_be_updated_and_deleted(): void
    {
        $this->post('/users/roles', ['name' => 'CUSTOM', 'display_name' => 'Custom', 'permission_ids' => []])->assertSessionHasNoErrors();
        $role = $this->role('agency-a', 'CUSTOM');
        $this->put('/users/roles/'.$role->id, ['name' => 'CUSTOM', 'display_name' => 'Updated', 'permission_ids' => [$this->permission('agency-a')]])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('permission_role', ['accountBookId' => $this->agencies->id('agency-a'), 'role_id' => $role->id, 'permission_id' => $this->permission('agency-a')]);
        $this->post('/users/permissions', ['name' => 'custom.delete', 'display_name' => 'Delete', 'role_ids' => [$role->id]])->assertSessionHasNoErrors();
        $permission = $this->permission('agency-a', 'custom.delete');
        $this->put('/users/permissions/'.$permission, ['name' => 'custom.delete', 'display_name' => 'Updated', 'role_ids' => []])->assertSessionHasNoErrors();
        $this->delete('/users/permissions/'.$permission)->assertRedirect('/users/permissions');
        $this->delete('/users/roles/'.$role->id)->assertRedirect('/users/roles');
        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
        $this->assertDatabaseMissing('permissions', ['id' => $permission]);
        $this->delete('/users/roles/'.$this->role('agency-a')->id)->assertStatus(409);
    }

    #[DataProvider('invalidDatabaseAssignments')]
    public function test_composite_foreign_keys_reject_cross_agency_assignments(string $edge): void
    {
        $this->expectException(QueryException::class);
        if ($edge === 'membership') {
            DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('shared-a'))->update(['role_id' => $this->role('agency-b')->id]);
        } else {
            DB::table('permission_role')->insert(['accountBookId' => $this->agencies->id('agency-a'),
                'role_id' => $this->role($edge === 'role' ? 'agency-b' : 'agency-a')->id,
                'permission_id' => $this->permission($edge === 'permission' ? 'agency-b' : 'agency-a')]);
        }
    }

    public static function invalidDatabaseAssignments(): array
    {
        return [['role'], ['permission'], ['membership']];
    }

    #[DataProvider('invalidOwners')]
    public function test_every_role_and_permission_requires_an_existing_agency(string $table, ?string $owner): void
    {
        $this->expectException(QueryException::class);
        DB::table($table)->insert(['accountBookId' => $owner, 'name' => 'invalid.owner', 'display_name' => 'Invalid']);
    }

    public static function invalidOwners(): array
    {
        return [['roles', null], ['permissions', null],
            ['roles', '99999999-9999-4999-8999-999999999999'], ['permissions', '99999999-9999-4999-8999-999999999999']];
    }

    public function test_legacy_shared_user_cannot_inherit_a_foreign_membership_role(): void
    {
        $shared = $this->agencies->user('shared-user');
        $this->assertTrue($shared->hasPermission('users.users.manage', $this->agencies->id('agency-a')));
        $this->assertFalse($shared->hasPermission('users.users.manage', $this->agencies->id('agency-b')));
        DB::table('User')->where('id', $shared->id)->update(['role_id' => $this->role('agency-b')->id]);
        $this->assertFalse($shared->fresh()->hasPermission('users.users.manage', $this->agencies->id('agency-b')));
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('shared-a'))->update(['active' => false]);
        $this->assertFalse($shared->hasPermission('users.users.manage', $this->agencies->id('agency-a')));
        $this->assertFalse($shared->hasPermission('travel.packages.view', $this->agencies->id('agency-b')));
        $this->assertTrue($this->agencies->user('user-b')->hasPermission('travel.packages.view', $this->agencies->id('agency-b')));
    }

    public function test_user_role_assignment_changes_only_the_selected_membership(): void
    {
        $before = (array) DB::table('User')->where('id', $this->agencies->id('shared-user'))->first();
        $other = (array) DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('shared-b'))->first();
        $this->put('/users/users/'.$before['id'], ['name' => $before['name'], 'email' => $before['email'],
            'active' => true, 'role_id' => $this->role('agency-a', 'TICKETING')->id])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => $this->agencies->id('shared-a'), 'role_id' => $this->role('agency-a', 'TICKETING')->id]);
        $this->assertSame($before, (array) DB::table('User')->where('id', $before['id'])->first());
        $this->assertSame($other, (array) DB::table('AtlasCompanyMembership')->where('id', $other['id'])->first());
        $this->put('/users/users/'.$before['id'], ['name' => $before['name'], 'email' => $before['email'],
            'active' => true, 'role_id' => $this->role('agency-b')->id])->assertSessionHasErrors('role_id');
        $this->put('/users/users/'.$this->agencies->id('user-b'), ['role_id' => $this->role('agency-a')->id])->assertNotFound();
    }

    public function test_legacy_shared_credentials_are_protected_and_foreign_membership_is_denied(): void
    {
        $user = $this->agencies->user('shared-user');
        $this->put('/users/users/'.$user->id, ['name' => $user->name, 'email' => 'changed@example.test', 'active' => true, 'role_id' => $this->role('agency-a')->id])->assertSessionHasErrors('email');
        $this->put('/users/users/'.$user->id, ['name' => $user->name, 'email' => $user->email, 'active' => false, 'role_id' => $this->role('agency-a')->id])->assertSessionHasNoErrors();
        $this->assertTrue($user->fresh()->active);
        $this->assertNull(app(AgencyAccess::class)->role($user, $this->agencies->id('agency-b')));
    }

    public function test_switching_recovers_from_a_revoked_selection_only_to_an_active_membership(): void
    {
        $this->actingAs($this->agencies->user('shared-user'))->withSession(['atlas_account_book_id' => $this->agencies->id('agency-inactive')]);
        $this->post('/company/switch', ['company_id' => $this->agencies->id('agency-a')])
            ->assertRedirect('/dashboard')->assertSessionHas('atlas_account_book_id', $this->agencies->id('agency-a'));
        $this->post('/company/switch', ['company_id' => $this->agencies->id('agency-inactive')])->assertForbidden();
    }

    public function test_agency_role_permissions_never_grant_platform_access_or_enable_promotion(): void
    {
        $this->get('/platform')->assertRedirect('/platform/login');
        $this->expectException(ValidationException::class);
        app(PlatformOwnerAccessService::class)->changeAccess($this->agencies->id('user-a'), true, 'test-execution-context');
    }
}
