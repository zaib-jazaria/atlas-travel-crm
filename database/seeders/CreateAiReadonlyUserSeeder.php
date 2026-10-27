<?php

namespace Database\Seeders;

use App\Services\Assistant\SqlReportCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class CreateAiReadonlyUserSeeder extends Seeder
{
    public function run(): void
    {
        $provisioning = config('database.connections.ai_provisioning');
        $runtime = config('database.connections.ai_readonly');
        if (! in_array($provisioning['driver'] ?? null, ['mysql', 'mariadb'], true) || ! in_array($runtime['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('This explicit seeder supports MySQL/MariaDB only. PostgreSQL setup is documented in AI_SQL_REPORTING.md; no account was changed.');
        }
        $username = (string) ($runtime['username'] ?? '');
        $password = (string) ($runtime['password'] ?? '');
        $database = (string) ($runtime['database'] ?? '');
        $host = (string) config('sql_reporting.provision_host');
        if (! preg_match('/^ai_[a-z0-9_]{3,28}$/D', $username) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$/D', $host)
            || strlen($password) < 24 || count(array_unique(str_split($password))) < 12 || $username === ($provisioning['username'] ?? null) || ! filled($provisioning['username'] ?? null)
            || ! filled($provisioning['password'] ?? null) || $database !== ($provisioning['database'] ?? null)) {
            throw new RuntimeException('Configure separate provisioning credentials, an ai_-prefixed account, an exact account host, a matching database, and a password of at least 24 characters.');
        }
        SqlReportCatalog::identifier($database);
        $tables = config('sql_reporting.allowed_tables', []);
        if ($tables === [] || array_diff($tables, app(SqlReportCatalog::class)->approvedTables()) !== []) {
            throw new RuntimeException('AI_DB_ALLOWED_TABLES must explicitly name approved reporting tables or views.');
        }
        foreach ($tables as $table) {
            SqlReportCatalog::identifier($table);
        }
        try {
            $connection = DB::connection('ai_provisioning');
            $connection->disableQueryLog();
            foreach ($tables as $table) {
                if (! $connection->selectOne('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$database, $table])) {
                    throw new RuntimeException('missing_reporting_table');
                }
            }
            $existing = $connection->selectOne('SELECT User FROM mysql.user WHERE User = ? AND Host = ?', [$username, $host]);
            $pdo = $connection->getPdo();
            $account = $pdo->quote($username).'@'.$pdo->quote($host);
            if ($existing !== null) {
                config(['database.connections.ai_account_verification' => [...$provisioning, 'username' => $username, 'password' => $password]]);
                DB::purge('ai_account_verification');
                $verification = DB::connection('ai_account_verification');
                $verification->disableQueryLog();
                // Authentication proves this configuration owns the existing account. Passwords are never reset.
                $verification->getPdo();
                $this->verifyGrants($connection->select('SHOW GRANTS FOR '.$account), $database, $tables);
            } else {
                $connection->unprepared('CREATE USER '.$account.' IDENTIFIED BY '.$pdo->quote($password));
            }
            foreach ($tables as $table) {
                $connection->unprepared('GRANT SELECT ON `'.$database.'`.`'.$table.'` TO '.$account);
            }
            $this->verifyGrants($connection->select('SHOW GRANTS FOR '.$account), $database, $tables);
        } catch (Throwable) {
            throw new RuntimeException('Read-only account provisioning could not be verified. Check the separate provisioning account privileges, account ownership, allowed tables, and configuration. No password was reset; inspect grants before rerunning.');
        } finally {
            DB::disconnect('ai_account_verification');
            config(['database.connections.ai_account_verification' => null]);
        }
        $this->command?->info('Verified SELECT-only grants on the explicitly approved tables. No existing password was changed.');
    }

    /** @param list<object> $grants
     * @param  list<string>  $tables
     */
    public function verifyGrants(array $grants, string $database, array $tables): void
    {
        if ($grants === []) {
            throw new RuntimeException('unverified_grants');
        }
        foreach ($grants as $row) {
            $grant = (string) array_values((array) $row)[0];
            if (preg_match('/^GRANT USAGE ON \*\.\* TO /D', $grant) && ! str_contains($grant, 'WITH GRANT OPTION')) {
                continue;
            }
            if (! preg_match('/^GRANT SELECT ON `([^`]+)`\.`([^`]+)` TO [^\r\n]+$/D', $grant, $matches)
                || $matches[1] !== $database || ! in_array($matches[2], $tables, true) || str_contains($grant, 'WITH GRANT OPTION')) {
                throw new RuntimeException('existing_account_has_unapproved_grants');
            }
        }
    }
}
