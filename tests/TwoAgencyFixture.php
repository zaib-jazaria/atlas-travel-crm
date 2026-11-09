<?php

namespace Tests;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use OutOfBoundsException;

/** Disposable fixtures, not seeders or a replay of application migrations. */
final class TwoAgencyFixture
{
    /** @param array<string, string> $ids */
    private function __construct(private array $ids) {}

    public static function assertDisposableDatabase(): void
    {
        if (! app()->environment('testing') || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.driver') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || ! in_array(config('database.connections.sqlite.url'), [null, ''], true)) {
            throw new LogicException('Two-agency fixtures require PHPUnit SQLite :memory:.');
        }
        if ((int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys !== 1) {
            throw new LogicException('Two-agency fixtures require enabled foreign keys.');
        }
    }

    public static function create(bool $agencyRoles = true, bool $independentIdentities = false): self
    {
        self::assertDisposableDatabase();
        self::createSchema($agencyRoles, $independentIdentities);
        $keys = ['agency-a', 'agency-b', 'agency-inactive', 'user-a', 'user-b', 'shared-user',
            'membership-a', 'membership-b', 'shared-a', 'shared-b', 'inactive-membership', 'inactive-agency-membership',
            'branch-a', 'branch-b', 'employee-a', 'employee-b', 'shared-employee-a', 'shared-employee-b',
            'account-a', 'account-b', 'journal-a', 'journal-b', 'journal-line-a', 'journal-line-b',
            'payroll-a', 'payroll-b', 'payroll-line-a', 'payroll-line-b'];
        if ($independentIdentities) {
            $keys = [...$keys, 'shared-user-b', 'inactive-user-b', 'inactive-agency-user'];
        }
        $fixture = new self(array_combine($keys, array_map(fn (): string => (string) Str::uuid(), $keys)));
        $now = now()->toDateTimeString();

        foreach (['agency-a', 'agency-b', 'agency-inactive'] as $key) {
            DB::table('AccountBook')->insert(['id' => $fixture->id($key), 'code' => strtoupper($key),
                'name' => ucfirst(str_replace('-', ' ', $key)), 'baseCurrency' => 'MYR',
                'active' => $key !== 'agency-inactive', 'createdAt' => $now, 'updatedAt' => $now]);
        }
        $roleIds = [];
        foreach ($agencyRoles ? ['agency-a', 'agency-b', 'agency-inactive'] : ['agency-a'] as $agency) {
            $permissions = [];
            foreach (['dashboard.view', 'travel.packages.view', 'travel.packages.manage', 'users.users.view', 'users.users.manage',
                'users.roles.view', 'users.roles.manage', 'users.permissions.view', 'users.permissions.manage', 'use-assistant'] as $key) {
                $permissions[$key] = Permission::factory()->create(['accountBookId' => $agencyRoles ? $fixture->id($agency) : null, 'name' => $key]);
            }
            $admin = Role::factory()->create(['accountBookId' => $agencyRoles ? $fixture->id($agency) : null, 'name' => 'ADMIN', 'display_name' => 'Admin']);
            $ticketing = Role::factory()->create(['accountBookId' => $agencyRoles ? $fixture->id($agency) : null, 'name' => 'TICKETING', 'display_name' => 'Ticketing']);
            if ($agencyRoles) {
                $admin->permissions()->attach(array_map(fn (Permission $permission): int => $permission->id, $permissions));
                $ticketing->permissions()->attach(array_map(fn (string $key): int => $permissions[$key]->id,
                    ['dashboard.view', 'travel.packages.view', 'travel.packages.manage', 'use-assistant']));
            } else {
                foreach ($permissions as $key => $permission) {
                    DB::table('permission_role')->insert(['role_id' => $admin->id, 'permission_id' => $permission->id]);
                    if (in_array($key, ['dashboard.view', 'travel.packages.view', 'travel.packages.manage', 'use-assistant'], true)) {
                        DB::table('permission_role')->insert(['role_id' => $ticketing->id, 'permission_id' => $permission->id]);
                    }
                }
            }
            $roleIds[$agency] = ['ADMIN' => $admin->id, 'CLERK' => $ticketing->id];
        }
        $adminId = $roleIds['agency-a']['ADMIN'];
        $ticketingId = $roleIds[$agencyRoles ? 'agency-b' : 'agency-a']['CLERK'];
        $users = ['user-a' => ['agency-a', 'ADMIN', $adminId], 'user-b' => ['agency-b', 'CLERK', $ticketingId],
            'shared-user' => ['agency-a', 'ADMIN', $adminId]];
        if ($independentIdentities) {
            $users += ['shared-user-b' => ['agency-b', 'CLERK', $ticketingId], 'inactive-user-b' => ['agency-b', 'CLERK', $ticketingId],
                'inactive-agency-user' => ['agency-inactive', 'ADMIN', $roleIds['agency-inactive']['ADMIN']]];
        }
        foreach ($users as $key => [$agency, $legacyRole, $roleId]) {
            DB::table('User')->insert(['id' => $fixture->id($key), 'name' => $key, 'email' => ($key === 'shared-user-b' ? 'shared-user' : $key).'@example.test',
                'passwordHash' => Hash::make('FixturePassword123!'), 'role' => $legacyRole, 'role_id' => $roleId,
                'accountBookId' => $fixture->id($agency), 'active' => true, 'createdAt' => $now, 'updatedAt' => $now]);
        }
        foreach (['membership-a' => ['user-a', 'agency-a', 'ADMIN', true], 'membership-b' => ['user-b', 'agency-b', 'CLERK', true],
            'shared-a' => ['shared-user', 'agency-a', 'ADMIN', true], 'shared-b' => [$independentIdentities ? 'shared-user-b' : 'shared-user', 'agency-b', 'CLERK', true],
            'inactive-membership' => [$independentIdentities ? 'inactive-user-b' : 'user-a', 'agency-b', 'ADMIN', false],
            'inactive-agency-membership' => [$independentIdentities ? 'inactive-agency-user' : 'shared-user', 'agency-inactive', 'ADMIN', true]] as $key => [$user, $agency, $role, $active]) {
            DB::table('AtlasCompanyMembership')->insert(['id' => $fixture->id($key), 'userId' => $fixture->id($user),
                'accountBookId' => $fixture->id($agency), 'role' => $role, 'role_id' => $agencyRoles ? $roleIds[$agency][$role] : null, 'active' => $active, 'createdAt' => $now]);
        }
        foreach (['a', 'b'] as $suffix) {
            $agencyId = $fixture->id('agency-'.$suffix);
            DB::table('AtlasBranch')->insert(['id' => $fixture->id('branch-'.$suffix), 'accountBookId' => $agencyId,
                'code' => 'HQ', 'name' => 'Head office', 'isHeadOffice' => true, 'createdAt' => $now, 'updatedAt' => $now]);
            foreach (['employee-'.$suffix => 'user-'.$suffix, 'shared-employee-'.$suffix => ($independentIdentities && $suffix === 'b' ? 'shared-user-b' : 'shared-user')] as $employee => $user) {
                DB::table('AtlasEmployee')->insert(['id' => $fixture->id($employee), 'accountBookId' => $agencyId,
                    'branchId' => $fixture->id('branch-'.$suffix), 'userId' => $fixture->id($user),
                    'employeeNo' => strtoupper($employee), 'fullName' => $employee, 'email' => $user.'@example.test',
                    'employmentStatus' => 'ACTIVE', 'createdAt' => $now, 'updatedAt' => $now]);
            }
            DB::table('Account')->insert(['id' => $fixture->id('account-'.$suffix), 'accountBookId' => $agencyId,
                'code' => '1000', 'name' => 'Cash', 'type' => 'ASSET', 'createdAt' => $now, 'updatedAt' => $now]);
            DB::table('JournalEntry')->insert(['id' => $fixture->id('journal-'.$suffix), 'accountBookId' => $agencyId,
                'number' => 'JV-001', 'date' => '2026-01-01', 'description' => 'Ownership evidence',
                'totalDebit' => '100.00', 'totalCredit' => '100.00', 'createdAt' => $now, 'updatedAt' => $now]);
            DB::table('JournalLine')->insert(['id' => $fixture->id('journal-line-'.$suffix), 'journalId' => $fixture->id('journal-'.$suffix),
                'accountId' => $fixture->id('account-'.$suffix), 'debit' => '100.00', 'credit' => '0.00']);
            DB::table('AtlasPayrollRun')->insert(['id' => $fixture->id('payroll-'.$suffix), 'accountBookId' => $agencyId,
                'year' => 2026, 'month' => 1, 'createdById' => $fixture->id('user-'.$suffix), 'createdAt' => $now, 'updatedAt' => $now]);
            DB::table('AtlasPayrollLine')->insert(['id' => $fixture->id('payroll-line-'.$suffix), 'payrollRunId' => $fixture->id('payroll-'.$suffix),
                'employeeId' => $fixture->id('employee-'.$suffix), 'grossWages' => '1000.00', 'createdAt' => $now, 'updatedAt' => $now]);
        }

        return $fixture;
    }

    public function id(string $key): string
    {
        return $this->ids[$key] ?? throw new OutOfBoundsException('Unknown fixture key: '.$key);
    }

    public function user(string $key): User
    {
        return User::query()->findOrFail($this->id($key));
    }

    /** @return array<string, string> */
    public function ids(): array
    {
        return $this->ids;
    }

    /**
     * Derive baseline columns, defaults, unique indexes and FKs from the actual schema.
     * SQLite requires inline FKs and CHECKs instead of PostgreSQL enum types.
     * TEXT[] defaults are represented as JSON text; this is not PostgreSQL parity testing.
     * Only the current role/flag/email additions needed by these fixtures are included.
     */
    private static function createSchema(bool $agencyRoles, bool $independentIdentities): void
    {
        foreach (['roles', 'permissions'] as $table) {
            Schema::create($table, function (Blueprint $blueprint) use ($table, $agencyRoles): void {
                $blueprint->id();
                $blueprint->string('accountBookId')->nullable(! $agencyRoles);
                $blueprint->foreign('accountBookId')->references('id')->on('AccountBook')->restrictOnDelete();
                $blueprint->string('name', $table === 'roles' ? 100 : 150);
                $blueprint->unique(['accountBookId', 'name']);
                $blueprint->unique(['accountBookId', 'id']);
                $blueprint->string('display_name', 150);
                $blueprint->text('description')->nullable();
                $blueprint->timestamps();
            });
        }
        Schema::create('permission_role', function (Blueprint $table) use ($agencyRoles): void {
            $table->string('accountBookId')->nullable(! $agencyRoles);
            $table->foreign(['accountBookId', 'role_id'])->references(['accountBookId', 'id'])->on('roles')->cascadeOnDelete();
            $table->foreign(['accountBookId', 'permission_id'])->references(['accountBookId', 'id'])->on('permissions')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['permission_id', 'role_id']);
            $table->index('role_id');
        });
        $source = file_get_contents(database_path('schema/atlas_baseline.sql'));
        if ($source === false) {
            throw new LogicException('Cannot read baseline fixture schema.');
        }
        preg_match_all('/CREATE TYPE "([^"]+)" AS ENUM \(([^;]+)\);/', $source, $enums, PREG_SET_ORDER);
        $types = array_column($enums, 2, 1);
        preg_match_all('/CREATE TABLE "([^"]+)" \((.*?)\n\);/s', $source, $tables, PREG_SET_ORDER);
        if (count($tables) !== 72) {
            throw new LogicException('Baseline table inventory changed; review fixture/schema coverage.');
        }
        foreach ($tables as [, $name, $body]) {
            $body = preg_replace_callback('/"(\w+)" "(\w+)"/', function (array $match) use ($types): string {
                return isset($types[$match[2]]) ? '"'.$match[1].'" TEXT CHECK ("'.$match[1].'" IN ('.$types[$match[2]].'))' : $match[0];
            }, $body);
            $body = str_replace('TEXT[] DEFAULT ARRAY[]::TEXT[]', "TEXT DEFAULT '[]'", $body);
            if ($name === 'User') {
                $body = '"role_id" INTEGER, "is_platform_owner" BOOLEAN NOT NULL DEFAULT false,'.PHP_EOL.$body;
                $body .= ', CONSTRAINT "User_role_id_foreign" FOREIGN KEY ("role_id") REFERENCES "roles" ("id") ON DELETE RESTRICT';
                if ($independentIdentities) {
                    $body .= ', UNIQUE ("accountBookId", "id"), CHECK (NOT is_platform_owner OR "accountBookId" IS NULL)';
                }
            } elseif ($name === 'AtlasCompanyMembership') {
                $body = '"role_id" INTEGER'.($agencyRoles ? ' NOT NULL' : '').','.PHP_EOL.$body;
                $body .= ', FOREIGN KEY ("accountBookId", "role_id") REFERENCES "roles" ("accountBookId", "id") ON DELETE RESTRICT';
                if ($independentIdentities) {
                    $body .= ', FOREIGN KEY ("accountBookId", "userId") REFERENCES "User" ("accountBookId", "id") ON DELETE CASCADE ON UPDATE RESTRICT';
                }
            } elseif ($name === 'AtlasEmployee') {
                $body = '"email" VARCHAR(255),'.PHP_EOL.$body;
            }
            preg_match_all('/ALTER TABLE "'.preg_quote($name, '/').'" ADD (CONSTRAINT [^;]+);/', $source, $foreignKeys);
            foreach ($foreignKeys[1] as $foreignKey) {
                $body .= ','.PHP_EOL.$foreignKey;
            }
            DB::statement('CREATE TABLE "'.$name.'" ('.$body.')');
        }
        preg_match_all('/CREATE (?:UNIQUE )?INDEX [^;]+;/', $source, $indexes);
        foreach ($indexes[0] as $index) {
            if ($independentIdentities && str_contains($index, '"User_email_key"')) {
                continue;
            }
            DB::statement($index);
        }
        if ($independentIdentities) {
            DB::statement('CREATE UNIQUE INDEX user_agency_email_unique ON "User" ("accountBookId", LOWER(TRIM(email))) WHERE "accountBookId" IS NOT NULL');
            DB::statement('CREATE UNIQUE INDEX user_platform_email_unique ON "User" (LOWER(TRIM(email))) WHERE "accountBookId" IS NULL');
            DB::statement('CREATE UNIQUE INDEX account_book_login_code_unique ON "AccountBook" (LOWER(TRIM(code)))');
        }
        Schema::create('AtlasUserInvitation', function (Blueprint $table): void {
            $table->text('userId')->primary();
            $table->string('email');
            $table->char('tokenHash', 64)->unique();
            $table->timestamp('expiresAt');
            $table->timestamp('acceptedAt')->nullable();
            $table->timestamp('createdAt');
            $table->foreign('userId')->references('id')->on('User')->cascadeOnDelete();
        });
    }
}
