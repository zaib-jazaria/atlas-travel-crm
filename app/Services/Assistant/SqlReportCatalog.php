<?php

namespace App\Services\Assistant;

use App\Support\AtlasResources;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SqlReportCatalog
{
    /** @return array<string, array<string, mixed>> */
    public function definitions(): array
    {
        $sources = [];
        foreach (AtlasResources::MODULES as $module => $resources) {
            foreach ($resources as $resource => $definition) {
                $permission = match ($resource) {
                    'cash-payments', 'cash-receipts', 'transfers' => 'banks',
                    'credit-notes', 'debit-notes' => 'adjustments',
                    'sales-orders', 'purchase-orders' => 'orders',
                    default => $resource,
                };
                $sources[str_replace('-', '_', $module.'_'.$resource)] = [
                    'table' => $definition['table'], 'module' => $module, 'label' => $definition['label'],
                    'permission' => $module.'.'.$permission.'.view', 'roles' => $definition['roles'], 'tenant' => 'accountBookId',
                    'columns' => array_values(array_unique(['id', ...$definition['columns'], ...match ($resource) {
                        'invoices', 'supplier-bills' => ['customerId', 'supplierId', 'currency'],
                        'bookings' => ['customerId', 'packageId', 'departureId', 'salesUserId', 'commissionStatus', 'commissionAmount'],
                        'departures' => ['packageId'],
                        'leave', 'claims', 'attendance' => ['employeeId'],
                        default => [],
                    }])),
                ];
            }
        }
        foreach (['users' => 'User', 'roles' => 'roles', 'permissions' => 'permissions'] as $resource => $table) {
            $sources['users_'.$resource] = ['table' => $table, 'module' => 'users', 'label' => ucfirst($resource),
                'permission' => 'users.'.$resource.'.view', 'roles' => ['OWNER', 'ADMIN'],
                'tenant' => 'accountBookId',
                'columns' => $resource === 'users' ? ['id', 'name', 'email', 'role', 'active', 'staffId'] : ['id', 'name', 'display_name', 'description']];
        }
        $sources['marketing_materials'] = ['table' => 'atlas_marketing_materials', 'module' => 'marketing', 'label' => 'Marketing activity',
            'permission' => 'marketing.materials.view', 'roles' => ['OWNER', 'ADMIN', 'ACCOUNTANT', 'CLERK'],
            'tenant' => 'account_book_id', 'columns' => ['id', 'status', 'created_at', 'updated_at']];

        return $sources;
    }

    /** @return list<string> */
    public function approvedTables(): array
    {
        $tables = array_values(array_unique([...array_column($this->definitions(), 'table'), 'JournalEntry', 'JournalLine', 'Account', 'AtlasCompanyMembership']));
        $configured = config('sql_reporting.allowed_tables', []);

        return $configured === [] ? $tables : array_values(array_intersect($tables, $configured));
    }

    /** @return array<string, array<string, mixed>> */
    public function authorized(AssistantActor $actor): array
    {
        $schema = (string) config('sql_reporting.schema');
        self::identifier($schema);
        $sources = [];
        foreach ($this->definitions() as $name => $definition) {
            if (! in_array($actor->role, $definition['roles'], true) || ! $actor->allowsPermission($definition['permission']) || ! in_array($definition['table'], $this->approvedTables(), true)) {
                continue;
            }
            // These personal/manager-scoped resources retain their existing audited reporting actions.
            if (($actor->role === 'CLERK' && $name === 'travel_travellers') || (in_array($actor->role, ['CLERK', 'VIEWER'], true) && $definition['module'] === 'hr')) {
                continue;
            }
            if ($name === 'users_users' && array_diff(['AtlasCompanyMembership', 'roles'], $this->approvedTables()) !== []) {
                continue;
            }
            $table = $definition['table'];
            $columns = $this->columns($table);
            $available = array_column($columns, 'name');
            if ($available === [] || ($definition['tenant'] && ! in_array($definition['tenant'], $available, true))) {
                continue;
            }
            $selected = array_values(array_intersect($definition['columns'], $available));
            if ($selected === []) {
                continue;
            }
            $where = $definition['tenant'] ? self::quote($definition['tenant']).' = :__atlas_company' : 'TRUE';
            if ($name === 'users_users') {
                $where = self::quote($schema).'."User"."accountBookId" = :__atlas_company AND EXISTS (SELECT 1 FROM '.self::quote($schema).'."AtlasCompanyMembership" m WHERE m."userId" = '.self::quote($schema).'."User"."id" AND m."accountBookId" = :__atlas_company)';
            }
            $bindings = $definition['tenant'] ? ['__atlas_company' => $actor->companyId] : [];
            if (in_array($name, ['finance_cash_payments', 'finance_cash_receipts'], true)) {
                $where .= ' AND "kind" = '.($name === 'finance_cash_payments' ? "'PAYMENT'" : "'RECEIPT'");
            }
            if ($actor->role === 'CLERK' && in_array($name, ['travel_enquiries', 'travel_bookings'], true)) {
                $field = $name === 'travel_enquiries' ? 'assignedToUserId' : 'salesUserId';
                if (! in_array($field, $available, true)) {
                    continue;
                }
                $where .= ' AND '.self::quote($field).' = :__atlas_user';
                $bindings['__atlas_user'] = $actor->user->id;
            }
            $projection = implode(', ', array_map(self::quote(...), $selected));
            if ($name === 'users_users' && in_array('role', $selected, true)) {
                $roleExpression = '(SELECT r.name FROM '.self::quote($schema).'."AtlasCompanyMembership" m JOIN '.self::quote($schema).'.roles r ON r.id = m.role_id AND r."accountBookId" = m."accountBookId" WHERE m."userId" = '.self::quote($schema).'."User".id AND m."accountBookId" = :__atlas_company) AS "role"';
                $projection = implode(', ', array_map(fn (string $column): string => $column === 'role' ? $roleExpression : self::quote($column), $selected));
            }
            $sources[$name] = ['columns' => array_values(array_filter($columns, fn (array $column): bool => in_array($column['name'], $selected, true))),
                'module' => $definition['module'], 'label' => $definition['label'],
                'sql' => 'SELECT '.$projection.' FROM '.self::quote($schema).'.'.self::quote($table).' WHERE '.$where,
                'bindings' => $bindings];
        }
        if (in_array($actor->role, ['OWNER', 'ADMIN', 'ACCOUNTANT'], true) && $actor->allowsPermission('finance.reports.view')
            && array_diff(['JournalEntry', 'JournalLine', 'Account'], $this->approvedTables()) === []) {
            $prefix = self::quote($schema).'.';
            $required = ['JournalEntry' => ['id', 'date', 'accountBookId', 'status'], 'JournalLine' => ['journalId', 'accountId', 'debit', 'credit'], 'Account' => ['id', 'accountBookId', 'currency', 'code', 'name', 'type']];
            $valid = true;
            foreach ($required as $table => $fields) {
                $valid = $valid && array_diff($fields, array_column($this->columns($table), 'name')) === [];
            }
            if ($valid) {
                $sources['finance_ledger'] = ['module' => 'finance', 'label' => 'Authoritative posted ledger',
                    'columns' => array_map(fn (string $name): array => ['name' => $name, 'type_name' => in_array($name, ['debit', 'credit'], true) ? 'numeric' : ($name === 'date' ? 'date' : 'text')], ['date', 'currency', 'accountCode', 'accountName', 'accountType', 'debit', 'credit']),
                    'sql' => 'SELECT j."date", a."currency", a."code" AS "accountCode", a."name" AS "accountName", a."type" AS "accountType", l."debit", l."credit" FROM '.$prefix.'"JournalLine" l JOIN '.$prefix.'"JournalEntry" j ON j."id" = l."journalId" JOIN '.$prefix.'"Account" a ON a."id" = l."accountId" WHERE j."accountBookId" = :__atlas_company AND a."accountBookId" = :__atlas_company AND j."status" = \'POSTED\'',
                    'bindings' => ['__atlas_company' => $actor->companyId]];
            }
        }

        return $sources;
    }

    /** @return array<string, mixed> */
    public function context(AssistantActor $actor, string $question): array
    {
        $modules = [];
        foreach (['finance' => 'invoic|revenue|profit|overdue|pendapatan|keuntungan|invois|hasil|bank|payment|receipt|expense|belanja', 'hr' => 'leave|cuti|claim|tuntutan|employee|pekerja|payroll|gaji|attendance', 'travel' => 'booking|tempahan|package|pakej|departure|pelancong|enquir', 'users' => 'users|roles|permission|pengguna', 'settings' => 'branch|company profile|cawangan', 'marketing' => 'marketing|pemasaran'] as $module => $pattern) {
            if (preg_match('/'.$pattern.'/iu', $question)) {
                $modules[] = $module;
            }
        }
        $catalog = [];
        foreach ($this->authorized($actor) as $name => $source) {
            if ($modules !== [] && ! in_array($source['module'], $modules, true)) {
                continue;
            }
            $catalog[$name] = ['description' => $source['label'], 'columns' => array_map(fn (array $column): array => ['name' => $column['name'], 'type' => $column['type_name'] ?? $column['type'] ?? 'text'], $source['columns'])];
        }

        return ['dialect' => 'PostgreSQL', 'today' => now('Asia/Kuala_Lumpur')->toDateString(), 'sources' => $catalog,
            'definitions' => 'Sources are server-scoped; do not reference physical tables. Joins: travel_bookings.customerId = travel_travellers.id; finance_invoices.customerId = finance_customers.id; finance_supplier_bills.supplierId = finance_suppliers.id; hr_leave.employeeId = hr_employees.id. Only use fields actually supplied. Invoice statuses are DRAFT, ISSUED, PARTIAL, PAID, VOID. Cancelled invoices means VOID. Outstanding invoices: status NOT IN (PAID, VOID), including DRAFT and PARTIAL even if balance is zero; never add a positive-balance or ISSUED-only restriction unless explicitly requested; overdue: dueDate < CURRENT_DATE. Rejected leave: status REJECTED. For revenue/profit use ONLY finance_ledger: already POSTED entries; REVENUE = credit - debit, EXPENSE = debit - credit, profit = revenue - expense. Filter date by the requested period. Group currencies separately; never sum unlike currencies. Dates use Asia/Kuala_Lumpur. Ask clarification for ambiguous periods or definitions. Quote camelCase column names.'];
    }

    public static function identifier(string $value): void
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/D', $value)) {
            throw new RuntimeException('Invalid reporting identifier configuration.');
        }
    }

    public static function quote(string $value): string
    {
        self::identifier($value);

        return '"'.$value.'"';
    }

    /** @return list<array<string, mixed>> */
    private function columns(string $table): array
    {
        $connection = DB::connection('ai_readonly');
        $schema = (string) config('sql_reporting.schema');
        $key = 'ai-sql-schema:'.hash('sha256', json_encode([$connection->getConfig('host'), $connection->getDatabaseName(), $schema, $table]));

        return Cache::remember($key, 300, fn (): array => $connection->getSchemaBuilder()->getColumns($schema.'.'.$table));
    }
}
