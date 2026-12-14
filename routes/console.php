<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled Tasks
|--------------------------------------------------------------------------
|
| cPanel cron runs every 5 minutes.
|
*/

// Commission processing
Schedule::command('commission:process --limit=50')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->onOneServer();

// Ignite commission report synchronization
Schedule::command('ignite:sync-commission --batches=3')
    ->everyFiveMinutes()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(
        storage_path('logs/ignite-commission-sync.log')
    );

// Release expired inventory reservations
Schedule::command('reservations:release-expired')
    ->everyFiveMinutes()
    ->withoutOverlapping(1)
    ->runInBackground();

// Razorpay reconciliation
Schedule::command('razorpay:reconcile --limit=100')
    ->everyFiveMinutes()
    ->withoutOverlapping(15);

// Axis Freecharge reconciliation
Schedule::command('axispg:reconcile --apply --limit=10')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->when(fn () =>
        config('services.axispg.reconcile_enabled', false)
    );

// HDFC reconciliation
Schedule::command('hdfc:reconcile --limit=10')
    ->everyFiveMinutes()
    ->withoutOverlapping(15)
    ->when(fn () =>
        config('services.hdfc.reconcile_enabled', false)
    );

// Cleanup incomplete registrations after 30 minutes
Schedule::command('registration:cleanup --minutes=30 --dry-run')
    ->everyFiveMinutes()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(
        storage_path('logs/registration-cleanup.log')
    );