<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Support\AccessPermissions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\AgencyContextTestCase;
use Tests\TenantOwnershipEvidence;

/**
 * Target requirements, not approved legacy behavior. Only the documented current
 * outcome is marked incomplete; other regressions fail. Once fixed, assertions run.
 * Run this group with --fail-on-incomplete when the corresponding phase is delivered.
 */
#[Group('tenant-isolation-requirements')]
class TenantIsolationRequirementsTest extends AgencyContextTestCase
{
    #[Group('phase-2b')]
    public function test_primary_agency_requires_an_active_membership(): void
    {
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-a'))->update(['active' => false]);
        $context = $this->contextFor('user-a', 'agency-a');
        if ($context['status'] === 200 && $context['company'] === $this->agencies->id('agency-a')) {
            $this->markTestIncomplete('Phase 2B: User.accountBookId currently authorizes an inactive primary membership.');
        }
        $this->assertSame(403, $context['status']);
    }

    #[Group('phase-2b')]
    public function test_primary_agency_requires_an_existing_membership(): void
    {
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-a'))->delete();
        $context = $this->contextFor('user-a', 'agency-a');
        if ($context['status'] === 200 && $context['company'] === $this->agencies->id('agency-a')) {
            $this->markTestIncomplete('Phase 2B: primary-company fallback currently authorizes a missing membership.');
        }
        $this->assertSame(403, $context['status']);
    }

    #[Group('phase-2b')]
    public function test_primary_membership_permissions_override_the_global_identity_role(): void
    {
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('shared-a'))->update(['role' => 'VIEWER', 'role_id' => Role::factory()->create(['accountBookId' => $this->agencies->id('agency-a'), 'name' => 'VIEWER'])->id]);
        $permissions = $this->contextFor('shared-user', 'agency-a')['permissions'];
        if (in_array('users.users.manage', $permissions, true)) {
            $this->markTestIncomplete('Phase 2B/2C: User.role_id currently overrides a primary VIEWER membership.');
        }
        $this->assertNotContains('users.users.manage', $permissions);
    }

    #[Group('phase-2b')]
    public function test_secondary_viewer_membership_has_no_ticketing_write_permission(): void
    {
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('membership-b'))->update(['role' => 'VIEWER', 'role_id' => Role::factory()->create(['accountBookId' => $this->agencies->id('agency-b'), 'name' => 'VIEWER'])->id]);
        $permissions = $this->contextFor('user-b', 'agency-b')['permissions'];
        if (in_array('travel.packages.manage', $permissions, true)) {
            $this->markTestIncomplete('Phase 2B: VIEWER currently resolves to the TICKETING permission set.');
        }
        $this->assertNotContains('travel.packages.manage', $permissions);
    }

    #[Group('phase-2b')]
    public function test_unknown_role_adapter_does_not_grant_a_privileged_profile(): void
    {
        // Unknown enum values are not inserted into memberships; the adapter is the gap.
        $role = AccessPermissions::roleName('UNRECOGNIZED_ROLE');
        if ($role === 'TICKETING') {
            $this->markTestIncomplete('Phase 2B: unknown role strings currently default to TICKETING instead of denial.');
        }
        $this->assertNotContains($role, ['ADMIN', 'ACCOUNTANT', 'HR', 'TICKETING']);
    }

    #[Group('phase-2b')]
    public function test_invalid_selected_agency_is_rejected_instead_of_silently_retargeted(): void
    {
        $context = $this->contextFor('shared-user', 'agency-inactive');
        if ($context['status'] === 200 && $context['company'] === $this->agencies->id('agency-a')) {
            $this->markTestIncomplete('Phase 2B: an inactive selected agency silently falls back to Agency A.');
        }
        $this->assertSame(403, $context['status']);
    }

    #[Group('phase-2f')]
    public function test_every_direct_owned_baseline_table_has_an_account_book_foreign_key(): void
    {
        $gaps = TenantOwnershipEvidence::missingOwnershipForeignKeys();
        if ($gaps !== [] && array_diff($gaps, ['TourSupplierBillMatch', 'TravelReminder', 'document_sequence']) === []) {
            $this->markTestIncomplete('Phase 2F: ownership FKs are absent on '.implode(', ', $gaps).'; no constraints are added by Phase 2A.');
        }
        $this->assertSame([], $gaps);
    }
}
