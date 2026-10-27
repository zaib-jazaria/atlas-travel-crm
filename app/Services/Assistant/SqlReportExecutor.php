<?php

namespace App\Services\Assistant;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SqlReportExecutor
{
    /** @param array{sql: string, bindings: array<string, mixed>, sources: list<string>} $query
     * @return array{rows: list<array<string, mixed>>, truncated: bool}
     */
    public function execute(array $query): array
    {
        $connection = DB::connection('ai_readonly');
        if ($connection->getDriverName() !== 'pgsql' || ! is_string($connection->getConfig('username')) || $connection->getConfig('username') === '') {
            throw new RuntimeException('reporting_connection_unavailable');
        }
        $connection->disableQueryLog();

        return $connection->transaction(function () use ($connection, $query): array {
            $connection->statement('SET TRANSACTION READ ONLY');
            $timeout = max(100, min(10000, (int) config('sql_reporting.timeout_ms', 3000)));
            $connection->select("SELECT pg_catalog.set_config('statement_timeout', ?, true)", [(string) $timeout]);
            $connection->select("SELECT pg_catalog.set_config('lock_timeout', '500ms', true)");
            $connection->select("SELECT pg_catalog.set_config('search_path', 'pg_catalog', true)");
            $connection->select("SELECT pg_catalog.set_config('standard_conforming_strings', 'on', true)");
            $connection->select("SELECT pg_catalog.set_config('TimeZone', 'Asia/Kuala_Lumpur', true)");
            $this->assertRestrictedRole($connection);
            $maximum = max(1, min(500, (int) config('sql_reporting.max_rows', 100)));
            $maximumBytes = max(1024, min(1048576, (int) config('sql_reporting.max_result_bytes', 131072)));
            $rows = [];
            $bytes = 0;
            $truncated = false;
            foreach ($connection->cursor($query['sql'], $query['bindings']) as $row) {
                $value = (array) $row;
                $bytes += strlen(json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
                if (count($rows) >= $maximum || $bytes > $maximumBytes) {
                    $truncated = true;
                    break;
                }
                $rows[] = $value;
            }

            return ['rows' => $rows, 'truncated' => $truncated];
        });
    }

    public function assertRestrictedRole(Connection $connection): void
    {
        $role = $connection->selectOne('SELECT CASE WHEN rolsuper OR rolcreaterole OR rolcreatedb OR rolreplication OR rolbypassrls THEN 1 ELSE 0 END AS unsafe FROM pg_catalog.pg_roles WHERE rolname = CURRENT_USER');
        if ($role === null || (int) $role->unsafe !== 0) {
            throw new RuntimeException('unsafe_reporting_role');
        }
        $schema = (string) config('sql_reporting.schema');
        SqlReportCatalog::identifier($schema);
        $create = $connection->selectOne("SELECT CASE WHEN pg_catalog.has_schema_privilege(CURRENT_USER, ?, 'CREATE') THEN 1 ELSE 0 END AS unsafe", [$schema]);
        if ($create === null || (int) $create->unsafe !== 0) {
            throw new RuntimeException('unsafe_reporting_schema_grants');
        }
        $grants = $connection->select("SELECT c.relname AS name, CASE WHEN pg_catalog.has_table_privilege(c.oid, 'SELECT') THEN 1 ELSE 0 END AS readable, CASE WHEN pg_catalog.has_table_privilege(c.oid, 'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') THEN 1 ELSE 0 END AS writable FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relkind IN ('r', 'p', 'v', 'm', 'f')", [$schema]);
        $approved = app(SqlReportCatalog::class)->approvedTables();
        foreach ($grants as $grant) {
            if ((int) $grant->writable !== 0 || ((int) $grant->readable !== 0 && ! in_array($grant->name, $approved, true))) {
                throw new RuntimeException('unsafe_reporting_table_grants');
            }
        }
    }
}
