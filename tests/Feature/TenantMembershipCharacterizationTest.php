<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Support\AccessPermissions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\AgencyContextTestCase;

#[Group('tenant-characterization')]
class TenantMembershipCharacterizationTest extends AgencyContextTestCase
{
    public function test_agency_users_receive_only_their_own_context(): void
    {
        foreach (['user-a' => ['agency-a', 'Admin'], 'user-b' => ['agency-b', 'Ticketing']] as $user => [$agency, $label]) {
            $context = $this->contextFor($user);
            $this->assertSame(200, $context['status'], json_encode($context));
            $this->assertSame($this->agencies->id($agency), $context['company']);
            $this->assertSame($label, $context['label']);
        }
        $primary = $this->contextFor('shared-user', 'agency-a');
        $secondary = $this->contextFor('shared-user', 'agency-b');
        $this->assertContains('users.users.manage', $primary['permissions']);
        $this->assertNotContains('users.users.manage', $secondary['permissions']);
        $this->assertSame(403, $secondary['status']);
        $this->assertNull($secondary['company']);
        $this->assertSame($this->agencies->id('agency-a'), $this->agencies->user('shared-user')->accountBookId);
    }

    public function test_inactive_secondary_membership_and_inactive_agency_cannot_be_explicitly_selected(): void
    {
        $this->actingAs($this->agencies->user('user-a'))->post('/company/switch', ['company_id' => $this->agencies->id('agency-b')])->assertForbidden();
        $this->actingAs($this->agencies->user('shared-user'))->post('/company/switch', ['company_id' => $this->agencies->id('agency-inactive')])->assertForbidden();
        $this->actingAs($this->agencies->user('user-b'))->post('/company/switch', ['company_id' => $this->agencies->id('agency-a')])->assertForbidden();
    }

    public function test_switching_cannot_retarget_a_legacy_shared_identity(): void
    {
        $before = DB::table('User')->where('id', $this->agencies->id('shared-user'))->first();
        $this->actingAs($this->agencies->user('shared-user'))->post('/company/switch', ['company_id' => $this->agencies->id('agency-b')])->assertForbidden();
        $this->post('/company/switch', ['company_id' => $this->agencies->id('agency-a')])
            ->assertRedirect('/dashboard')->assertSessionHas('atlas_account_book_id', $this->agencies->id('agency-a'));
        $this->assertEquals($before, DB::table('User')->where('id', $this->agencies->id('shared-user'))->first());
    }

    public function test_inactive_agency_with_no_other_active_membership_is_denied(): void
    {
        DB::table('AccountBook')->where('id', $this->agencies->id('agency-a'))->update(['active' => false]);
        $this->assertSame(403, $this->contextFor('user-a', 'agency-a')['status']);
    }

    #[DataProvider('supportedMappings')]
    public function test_existing_supported_role_adapters(string $role, string $canonical, string $legacy): void
    {
        $this->assertSame($canonical, AccessPermissions::roleName($role));
        $this->assertSame($legacy, AccessPermissions::legacyRole($canonical));
    }

    /** @return array<string, array{string, string, string}> */
    public static function supportedMappings(): array
    {
        return ['admin' => ['ADMIN', 'ADMIN', 'ADMIN'], 'ticketing' => ['TICKETING', 'TICKETING', 'CLERK'],
            'legacy clerk' => ['CLERK', 'TICKETING', 'CLERK'], 'legacy owner is only agency admin' => ['OWNER', 'ADMIN', 'ADMIN']];
    }

    public function test_primary_membership_deactivation_revokes_access_and_switching(): void
    {
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-a'))->update(['active' => false]);
        $context = $this->contextFor('user-a', 'agency-a');
        $this->assertSame(403, $context['status']);
        $this->actingAs($this->agencies->user('user-a'))->post('/company/switch', ['company_id' => $this->agencies->id('agency-a')])->assertForbidden();
    }

    public function test_primary_permissions_follow_the_membership_role(): void
    {
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('shared-a'))->update(['role' => 'VIEWER', 'role_id' => $this->viewerRole('agency-a')->id]);
        $this->assertNotContains('users.users.manage', $this->contextFor('shared-user', 'agency-a')['permissions']);
    }

    public function test_viewer_and_unknown_role_values_do_not_map_to_ticketing(): void
    {
        $this->assertSame('VIEWER', AccessPermissions::roleName('VIEWER'));
        $this->assertSame('VIEWER', AccessPermissions::roleName('UNRECOGNIZED_ROLE'));
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-b'))->update(['role' => 'VIEWER', 'role_id' => $this->viewerRole('agency-b')->id]);
        $this->assertNotContains('travel.packages.manage', $this->contextFor('user-b', 'agency-b')['permissions']);
    }

    public function test_inactive_agency_session_is_denied_without_fallback(): void
    {
        $context = $this->contextFor('shared-user', 'agency-inactive');
        $this->assertSame(403, $context['status']);
        $this->assertNull($context['company']);
    }

    private function viewerRole(string $agency): Role
    {
        return Role::factory()->create(['accountBookId' => $this->agencies->id($agency), 'name' => 'VIEWER']);
    }

    public function test_all_fixture_identities_remain_non_platform_owners(): void
    {
        foreach (['user-a', 'user-b', 'shared-user'] as $key) {
            $this->assertFalse($this->agencies->user($key)->isPlatformOwner());
            $this->actingAs($this->agencies->user($key))->get('/platform')->assertRedirect('/platform/login');
        }
    }
}
