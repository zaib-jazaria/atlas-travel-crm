<?php

use App\Http\Controllers\TravelReminderController;
use App\Services\Finance\RecurringInvoiceService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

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
