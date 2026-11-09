<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\AgencyContextTestCase;
use Tests\TenantOwnershipEvidence;

class TenantOwnershipEvidenceTest extends AgencyContextTestCase
{
    public function test_fixtures_have_valid_uuid_identifiers_real_constraints_and_clean_ownership_evidence(): void
    {
        foreach ($this->agencies->ids() as $id) {
            $this->assertTrue(Str::isUuid($id));
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->assertSame([], TenantOwnershipEvidence::violations());
        $this->assertDatabaseCount('AccountBook', 3);
        $this->assertDatabaseCount('User', 3);
        $this->assertDatabaseCount('AtlasCompanyMembership', 6);
        $this->assertDatabaseCount('AtlasEmployee', 4);
        $this->assertDatabaseHas('AtlasEmployee', ['userId' => $this->agencies->id('shared-user'), 'accountBookId' => $this->agencies->id('agency-b')]);
    }

    public function test_existing_foreign_keys_reject_an_orphaned_direct_owner(): void
    {
        $this->expectException(QueryException::class);
        DB::table('Account')->where('id', $this->agencies->id('account-a'))->update(['accountBookId' => (string) Str::uuid()]);
    }

    public function test_existing_foreign_keys_reject_an_orphaned_indirect_parent(): void
    {
        $this->expectException(QueryException::class);
        DB::table('JournalLine')->where('id', $this->agencies->id('journal-line-a'))->update(['journalId' => (string) Str::uuid()]);
    }

    public function test_membership_uniqueness_rejects_duplicates_without_disabling_constraints(): void
    {
        $this->expectException(QueryException::class);
        DB::table('AtlasCompanyMembership')->insert(['id' => (string) Str::uuid(), 'userId' => $this->agencies->id('user-a'),
            'accountBookId' => $this->agencies->id('agency-a'), 'role' => 'ADMIN', 'active' => true]);
    }

    public function test_membership_foreign_keys_reject_nonexistent_global_identities(): void
    {
        $this->expectException(QueryException::class);
        DB::table('AtlasCompanyMembership')->insert(['id' => (string) Str::uuid(), 'userId' => (string) Str::uuid(),
            'accountBookId' => $this->agencies->id('agency-a'), 'role' => 'CLERK', 'active' => true]);
    }

    public function test_fixture_membership_roles_preserve_the_baseline_enum_contract(): void
    {
        $this->expectException(QueryException::class);
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('shared-b'))->update(['role' => 'UNRECOGNIZED_ROLE']);
    }

    public function test_indirect_ownership_is_derived_from_the_parent_not_an_invented_child_column(): void
    {
        $this->assertFalse(Schema::hasColumn('JournalLine', 'accountBookId'));
        $this->assertFalse(Schema::hasColumn('AtlasPayrollLine', 'accountBookId'));
        $journalRows = DB::table('JournalLine as line')->join('JournalEntry as journal', 'journal.id', '=', 'line.journalId')
            ->where('journal.accountBookId', $this->agencies->id('agency-a'))->pluck('line.id')->all();
        $payrollRows = DB::table('AtlasPayrollLine as line')->join('AtlasPayrollRun as run', 'run.id', '=', 'line.payrollRunId')
            ->where('run.accountBookId', $this->agencies->id('agency-b'))->pluck('line.id')->all();
        $this->assertSame([$this->agencies->id('journal-line-a')], $journalRows);
        $this->assertSame([$this->agencies->id('payroll-line-b')], $payrollRows);
    }

    public function test_evidence_detects_same_agency_mismatches_that_single_column_foreign_keys_allow(): void
    {
        DB::table('JournalLine')->where('id', $this->agencies->id('journal-line-a'))->update(['accountId' => $this->agencies->id('account-b')]);
        DB::table('AtlasPayrollLine')->where('id', $this->agencies->id('payroll-line-a'))->update(['employeeId' => $this->agencies->id('employee-b')]);
        DB::table('AtlasEmployee')->where('id', $this->agencies->id('employee-a'))->update(['branchId' => $this->agencies->id('branch-b')]);
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'), 'All referenced records exist; this is a tenant consistency gap.');
        $evidence = TenantOwnershipEvidence::violations();
        $this->assertSame([$this->agencies->id('journal-line-a')], $evidence['inconsistent-parents:JournalLine']);
        $this->assertSame([$this->agencies->id('payroll-line-a')], $evidence['inconsistent-parents:AtlasPayrollLine']);
        $this->assertSame([$this->agencies->id('employee-a')], $evidence['foreign-branch:AtlasEmployee']);
    }

    public function test_unknown_ownership_is_reported_without_backfill_or_record_modification(): void
    {
        $id = (string) Str::uuid();
        $unknownAgency = (string) Str::uuid();
        DB::table('document_sequence')->insert(['id' => $id, 'accountBookId' => $unknownAgency,
            'prefix' => 'EVIDENCE', 'nextValue' => 17, 'updatedAt' => now()]);
        $before = (array) DB::table('document_sequence')->where('id', $id)->first();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $evidence = TenantOwnershipEvidence::violations();
        $this->assertSame([$id], $evidence['unresolved-owner:document_sequence']);
        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(?:insert|update|delete|replace|alter|drop|create)\b/i', $sql);
        }
        $this->assertSame($before, (array) DB::table('document_sequence')->where('id', $id)->first());
        $this->assertDatabaseMissing('AccountBook', ['id' => $unknownAgency]);
    }

    public function test_existing_missing_ownership_foreign_keys_are_explicitly_identified(): void
    {
        $this->assertSame(['TourSupplierBillMatch', 'TravelReminder', 'document_sequence'], TenantOwnershipEvidence::missingOwnershipForeignKeys(),
            'Inventory changed: review constraints and update the later-phase requirement.');
    }

    public function test_inactive_identity_memberships_are_reported_as_evidence_without_reactivation(): void
    {
        DB::table('User')->where('id', $this->agencies->id('user-b'))->update(['active' => false]);
        $evidence = TenantOwnershipEvidence::violations();
        $this->assertSame([$this->agencies->id('membership-b')], $evidence['active-membership-inactive-user']);
        $this->assertFalse($this->agencies->user('user-b')->active);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => $this->agencies->id('membership-b'), 'active' => true]);
    }
}
