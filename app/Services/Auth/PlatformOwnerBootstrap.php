<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class PlatformOwnerBootstrap
{
    public function assertLocalTarget(string $database): void
    {
        $this->assertTarget($database, false);
    }

    private function assertTarget(string $database, bool $deployment): void
    {
        $environment = strtolower(app()->environment());
        if (! $deployment && ! in_array($environment, ['local', 'development', 'testing'], true)) {
            throw new RuntimeException('Platform Owner bootstrap is only available in local development and testing.');
        }

        $connection = DB::connection();
        if ($environment === 'testing' && $database === ':memory:' && $connection->getDriverName() === 'sqlite'
            && $connection->getDatabaseName() === ':memory:') {
            return;
        }

        if ($environment === 'testing' || $connection->getDriverName() !== 'pgsql' || $database === ''
            || $connection->getDatabaseName() !== $database
            || (! $deployment && ! in_array($connection->getConfig('host'), ['127.0.0.1', '::1'], true))
            || $connection->getConfig('read') || $connection->getConfig('write') || $connection->transactionLevel() !== 0) {
            throw new RuntimeException('Bootstrap requires the explicitly named PostgreSQL database and a local connection outside deployments.');
        }
    }

    /** Returns false when the configured owner has already been provisioned. */
    public function provision(string $database, string $name, string $email, #[\SensitiveParameter] string $password, bool $seeding = false): bool
    {
        $deployment = $seeding && app()->environment('production', 'staging');
        $this->assertTarget($database, $deployment);
        $name = trim($name);
        $email = mb_strtolower(trim($email));
        Validator::make(compact('name', 'email'), ['name' => ['required', 'string', 'max:160'], 'email' => ['required', 'email', 'max:255']])->validate();
        if (strlen($password) < 15 || strlen($password) > 72 || trim($password) === '' || str_contains($password, "\0")) {
            throw ValidationException::withMessages(['password' => 'Use a nonblank password of 15 to 72 bytes with no null characters.']);
        }

        $source = $seeding ? 'seeder:PlatformOwnerSeeder' : 'console:platform-owner:bootstrap';
        try {
            return DB::transaction(function () use ($database, $name, $email, $password, $seeding, $source, $deployment): bool {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                    DB::statement("SET LOCAL lock_timeout = '5s'");
                    DB::statement("SET LOCAL statement_timeout = '60s'");
                    $target = DB::selectOne("SELECT current_database() AS database, current_schema() AS schema, host(inet_server_addr()) AS address, to_regclass('public.user_platform_email_unique') AS identity_index");
                    if ($target->database !== $database || $target->schema !== 'public'
                        || (! $deployment && ! in_array($target->address, ['127.0.0.1', '::1'], true)) || $target->identity_index === null) {
                        throw ValidationException::withMessages(['database' => 'The connected database must be the named PostgreSQL database with the central identity schema applied.']);
                    }
                    // There may be no owner row to lock. Serialize bootstrap and identity inserts.
                    DB::statement('LOCK TABLE public."User" IN SHARE ROW EXCLUSIVE MODE');
                }

                $matchingEmail = User::query()->whereRaw('LOWER(TRIM(email)) = LOWER(TRIM(?))', [$email]);
                if ((clone $matchingEmail)->whereNotNull('accountBookId')->exists()) {
                    throw ValidationException::withMessages(['email' => 'This email is already used by an agency identity.']);
                }

                $central = (clone $matchingEmail)->whereNull('accountBookId')->first();
                $history = DB::table('platform_access_audits')->where('action', 'bootstrap');
                if ($seeding && $central?->isPlatformOwner() && (clone $history)->where('target_user_id', $central->id)->exists()) {
                    return false;
                }
                if ($central || User::query()->whereNull('accountBookId')->orWhere('is_platform_owner', true)->exists() || $history->exists()) {
                    throw ValidationException::withMessages(['email' => 'Initial Platform Owner provisioning is already complete or a central identity exists.']);
                }

                $owner = User::forceCreate([
                    'id' => (string) Str::uuid(), 'name' => $name, 'email' => $email,
                    'passwordHash' => Hash::make($password), 'active' => true, 'is_platform_owner' => true,
                    'accountBookId' => null, 'role_id' => null, 'role' => 'VIEWER',
                ]);
                DB::table('platform_access_audits')->insert([
                    'id' => (string) Str::uuid(), 'target_user_id' => $owner->id,
                    'previous_value' => false, 'new_value' => true, 'action' => 'bootstrap', 'source' => $source,
                    'actor_user_id' => null, 'actor_identity' => $deployment ? 'deployment:platform-owner-seeder' : 'local-console:'.($seeding ? 'development-seeder' : 'bootstrap-operator'),
                    'created_at' => now(),
                ]);

                return true;
            });
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            // Database exceptions can include bound credentials. Keep them out of console output and logs.
            throw new RuntimeException('Platform Owner provisioning failed. Verify the database and required schema.');
        }
    }
}
