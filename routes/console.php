<?php

use App\Http\Controllers\TravelReminderController;
use App\Services\Auth\PlatformOwnerAccessService;
use App\Services\Auth\PlatformOwnerBootstrap;
use App\Services\Finance\RecurringInvoiceService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('travel:refresh-reminders', function (TravelReminderController $reminders): void {
    DB::table('AccountBook')->where('active', true)->orderBy('id')
        ->select('id')->chunk(100, function ($companies) use ($reminders): void {
            foreach ($companies as $company) {
                $reminders->refresh($company->id);
            }
        });
})->purpose('Refresh travel follow-ups, payment due dates, documents and allotment deadlines');

Schedule::command('travel:refresh-reminders')->hourly()->withoutOverlapping();

Artisan::command('finance:generate-recurring', function (RecurringInvoiceService $recurring): void {
    $this->info($recurring->processDue().' recurring invoices generated.');
})->purpose('Generate due recurring customer invoices and post them to AR and the general ledger');

Schedule::command('finance:generate-recurring')->dailyAt('06:00')->withoutOverlapping();

Artisan::command('platform-owner:bootstrap {--database= : Exact name of the configured local database}', function (PlatformOwnerBootstrap $bootstrap): int {
    if (! $this->input->isInteractive()) {
        $this->error('Platform Owner bootstrap requires an interactive terminal.');

        return 1;
    }

    try {
        $database = (string) $this->option('database');
        $bootstrap->assertLocalTarget($database);
        $name = (string) $this->ask('Platform Owner name');
        $email = (string) $this->ask('Platform Owner email');
        $password = $this->secret('Platform Owner password (15–72 bytes)', false);
        $confirmation = $this->secret('Confirm password', false);
        if (! is_string($password) || ! is_string($confirmation) || ! hash_equals($password, $confirmation)) {
            $this->error('The passwords do not match.');

            return 1;
        }

        $bootstrap->provision($database, $name, $email, $password);
    } catch (ValidationException $exception) {
        $this->error($exception->validator->errors()->first());

        return 1;
    } catch (Throwable) {
        $this->error('Bootstrap could not complete. Use an interactive terminal with hidden password input and verify the named local database and schema.');

        return 1;
    }

    $this->info('Initial Platform Owner created. Sign in at /platform/login.');

    return 0;
})->purpose('Create the first central Platform Owner on an explicitly named local database');

Artisan::command('platform-owner:access {user : Existing user ID} {--grant : Grant Platform Owner access} {--revoke : Revoke Platform Owner access}', function (): int {
    $grant = (bool) $this->option('grant');
    if ($grant === (bool) $this->option('revoke')) {
        $this->error('Specify exactly one of --grant or --revoke.');

        return 1;
    }
    if (! Schema::hasColumn('User', 'is_platform_owner')) {
        $this->error('The Platform Owner migration has not been applied.');

        return 1;
    }
    if (! Schema::hasTable('platform_access_audits')) {
        $this->error('The Platform Owner audit migration has not been applied.');

        return 1;
    }
    $actorIdentity = 'console:unknown';
    // Diagnostic execution context only; this does not attest a human operator's identity.
    if (function_exists('posix_geteuid')) {
        $effectiveUserId = posix_geteuid();
        $account = function_exists('posix_getpwuid') ? posix_getpwuid($effectiveUserId) : false;
        $actorIdentity = 'os:uid:'.$effectiveUserId.':'.($account['name'] ?? 'unknown');
    } elseif (is_string(getenv('USERNAME')) && getenv('USERNAME') !== '') {
        $actorIdentity = 'os:user:'.getenv('USERNAME');
    }
    $sudoUser = getenv('SUDO_USER');
    if (is_string($sudoUser) && $sudoUser !== '') {
        $actorIdentity .= ';sudo:'.$sudoUser;
    }
    try {
        app(PlatformOwnerAccessService::class)->changeAccess((string) $this->argument('user'), $grant, $actorIdentity);
    } catch (ModelNotFoundException) {
        $this->error('No user exists with that ID.');

        return 1;
    } catch (ValidationException $exception) {
        $this->error($exception->errors()['user'][0] ?? 'Platform access change rejected.');

        return 1;
    } catch (Throwable $exception) {
        report($exception);
        $this->error('Platform access could not be changed. No privilege change was committed.');

        return 1;
    }
    $this->info($grant ? 'Platform Owner access granted.' : 'Platform Owner access revoked.');

    return 0;
})->purpose('Revoke platform access atomically; grants are blocked pending independently verified enrollment');
