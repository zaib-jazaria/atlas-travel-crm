<?php

namespace Tests\Feature;

use App\Services\Auth\AgencyRoleBackfill;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\TestCase;
use Tests\TwoAgencyFixture;

class AgencyRoleBackfillTest extends TestCase
{
    private TwoAgencyFixture $agencies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agencies = TwoAgencyFixture::create(false);
        DB::table('AccountBook')->where('id', $this->agencies->id('agency-a'))
            ->update(['code' => 'ATLASLOCAL', 'name' => 'Zafirah Travel & Tours Sdn Bhd']);
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['AccountBook', 'User', 'roles', 'permissions', 'permission_role', 'AtlasCompanyMembership'] as $table) {
            $snapshot[$table] = DB::table($table)->get()->toJson();
        }

        return $snapshot;
    }

    public function test_backfill_preserves_zafirah_ids_grants_identities_and_membership_states(): void
    {
        $roles = DB::table('roles')->get();
        $permissions = DB::table('permissions')->get();
        $links = DB::table('permission_role')->get();
        $before = $this->snapshot();
        DB::transaction(fn () => app(AgencyRoleBackfill::class)->run($this->agencies->id('agency-a')));
        foreach (['User', 'AccountBook'] as $table) {
            $this->assertSame($before[$table], DB::table($table)->get()->toJson());
        }
        foreach (['roles' => $roles, 'permissions' => $permissions] as $table => $rows) {
            foreach ($rows as $row) {
                $expected = (array) $row;
                $expected['accountBookId'] = $this->agencies->id('agency-a');
                $this->assertEquals($expected, (array) DB::table($table)->where('id', $row->id)->first());
            }
        }
        foreach ($links as $link) {
            $this->assertDatabaseHas('permission_role', ['role_id' => $link->role_id, 'permission_id' => $link->permission_id,
                'accountBookId' => $this->agencies->id('agency-a'), 'created_at' => $link->created_at]);
        }
        $this->assertDatabaseCount('roles', 6);
        $this->assertDatabaseCount('permissions', 30);
        $this->assertDatabaseCount('permission_role', 42);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => $this->agencies->id('inactive-membership'), 'active' => false]);
        foreach (DB::table('AtlasCompanyMembership')->get() as $membership) {
            $this->assertDatabaseHas('roles', ['id' => $membership->role_id, 'accountBookId' => $membership->accountBookId]);
        }
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function test_custom_roles_permissions_and_primary_assignments_are_not_consolidated_or_deleted(): void
    {
        $roleId = DB::table('roles')->insertGetId(['name' => 'CUSTOM_LEGACY', 'display_name' => 'Legacy custom']);
        $permissionId = DB::table('permissions')->insertGetId(['name' => 'obsolete.but.assigned', 'display_name' => 'Preserved']);
        DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        DB::table('User')->where('id', $this->agencies->id('shared-user'))->update(['role_id' => $roleId]);
        DB::transaction(fn () => app(AgencyRoleBackfill::class)->run($this->agencies->id('agency-a')));
        $this->assertDatabaseHas('roles', ['id' => $roleId, 'accountBookId' => $this->agencies->id('agency-a'), 'name' => 'CUSTOM_LEGACY']);
        $this->assertDatabaseHas('permissions', ['id' => $permissionId, 'name' => 'obsolete.but.assigned']);
        $this->assertDatabaseHas('permission_role', ['role_id' => $roleId, 'permission_id' => $permissionId]);
        $this->assertDatabaseHas('AtlasCompanyMembership', ['id' => $this->agencies->id('shared-a'), 'role_id' => $roleId]);
        $this->assertSame(3, DB::table('roles')->where('name', 'CUSTOM_LEGACY')->count());
        $this->assertSame(3, DB::table('permissions')->where('name', 'obsolete.but.assigned')->count());
    }

    public function test_unmapped_viewer_gets_an_owned_role_without_invented_permissions(): void
    {
        DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('shared-b'))->update(['role' => 'VIEWER']);
        DB::transaction(fn () => app(AgencyRoleBackfill::class)->run($this->agencies->id('agency-a')));
        $membership = DB::table('AtlasCompanyMembership')->where('id', $this->agencies->id('shared-b'))->first();
        $this->assertDatabaseHas('roles', ['id' => $membership->role_id, 'accountBookId' => $this->agencies->id('agency-b'), 'name' => 'VIEWER']);
        $this->assertSame(0, DB::table('permission_role')->where('role_id', $membership->role_id)->count());
    }

    public function test_wrong_zafirah_mapping_aborts_without_any_backfill(): void
    {
        $before = $this->snapshot();
        try {
            DB::transaction(fn () => app(AgencyRoleBackfill::class)->run(AgencyRoleBackfill::ZAFIRAH_ID));
            $this->fail('A different AccountBook ID must not be guessed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Zafirah identity', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_failure_during_membership_assignment_rolls_back_all_catalogue_changes(): void
    {
        $before = $this->snapshot();
        DB::unprepared("CREATE TRIGGER reject_role_backfill BEFORE UPDATE OF role_id ON AtlasCompanyMembership BEGIN SELECT RAISE(ABORT, 'Rejected fixture update'); END;");
        try {
            DB::transaction(fn () => app(AgencyRoleBackfill::class)->run($this->agencies->id('agency-a')));
            $this->fail('The fixture trigger must reject the backfill.');
        } catch (QueryException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_backfill_refuses_to_operate_without_a_transaction(): void
    {
        $this->expectException(LogicException::class);
        app(AgencyRoleBackfill::class)->run($this->agencies->id('agency-a'));
    }
}
