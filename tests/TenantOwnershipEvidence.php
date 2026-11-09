<?php

namespace Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only evidence over the baseline tables supported by TwoAgencyFixture. */
final class TenantOwnershipEvidence
{
    /** @return array<string, list<string>> */
    public static function violations(): array
    {
        TwoAgencyFixture::assertDisposableDatabase();
        $evidence = [];
        foreach (self::directTables() as $table) {
            $ids = DB::table($table.' as record')->where(function ($query): void {
                $query->whereNull('record.accountBookId')->orWhereNotExists(fn ($agency) => $agency->selectRaw('1')
                    ->from('AccountBook')->whereColumn('AccountBook.id', 'record.accountBookId'));
            })->orderBy('record.id')->pluck('record.id')->all();
            if ($ids !== []) {
                $evidence['unresolved-owner:'.$table] = $ids;
            }
        }
        foreach (['JournalLine' => ['journalId', 'JournalEntry', 'accountId', 'Account'],
            'AtlasPayrollLine' => ['payrollRunId', 'AtlasPayrollRun', 'employeeId', 'AtlasEmployee']] as $table => [$parentKey, $parent, $otherKey, $other]) {
            $ids = DB::table($table.' as child')->leftJoin($parent.' as parent', 'parent.id', '=', 'child.'.$parentKey)
                ->leftJoin($other.' as other', 'other.id', '=', 'child.'.$otherKey)
                ->where(fn ($query) => $query->whereNull('parent.id')->orWhereNull('other.id')
                    ->orWhereColumn('parent.accountBookId', '!=', 'other.accountBookId'))
                ->orderBy('child.id')->pluck('child.id')->all();
            if ($ids !== []) {
                $evidence['inconsistent-parents:'.$table] = $ids;
            }
        }
        $branches = DB::table('AtlasEmployee as employee')->join('AtlasBranch as branch', 'branch.id', '=', 'employee.branchId')
            ->whereColumn('employee.accountBookId', '!=', 'branch.accountBookId')->orderBy('employee.id')->pluck('employee.id')->all();
        if ($branches !== []) {
            $evidence['foreign-branch:AtlasEmployee'] = $branches;
        }
        $duplicates = DB::table('AtlasCompanyMembership')->select('userId', 'accountBookId')
            ->groupBy('userId', 'accountBookId')->havingRaw('COUNT(*) > 1')->get();
        if ($duplicates->isNotEmpty()) {
            $evidence['duplicate-memberships'] = $duplicates->map(fn ($row): string => $row->accountBookId.':'.$row->userId)->all();
        }
        $inactiveUsers = DB::table('AtlasCompanyMembership as membership')->join('User as user', 'user.id', '=', 'membership.userId')
            ->where('membership.active', true)->where('user.active', false)->orderBy('membership.id')->pluck('membership.id')->all();
        if ($inactiveUsers !== []) {
            // Evidence for review, not an instruction to reactivate users or remove memberships.
            $evidence['active-membership-inactive-user'] = $inactiveUsers;
        }

        return $evidence;
    }

    /** @return list<string> */
    public static function missingOwnershipForeignKeys(): array
    {
        TwoAgencyFixture::assertDisposableDatabase();
        $missing = [];
        foreach (self::directTables() as $table) {
            $foreignKeys = Schema::getForeignKeys($table);
            if (! collect($foreignKeys)->contains(fn (array $key): bool => $key['columns'] === ['accountBookId']
                && $key['foreign_table'] === 'AccountBook' && $key['foreign_columns'] === ['id'])) {
                $missing[] = $table;
            }
        }
        sort($missing, SORT_STRING);

        return $missing;
    }

    /** @return list<string> */
    private static function directTables(): array
    {
        return collect(Schema::getTables())->pluck('name')->reject(fn (string $table): bool => in_array($table, ['User', 'permission_role'], true))
            ->filter(fn (string $table): bool => Schema::hasColumn($table, 'accountBookId'))->sort()->values()->all();
    }
}
