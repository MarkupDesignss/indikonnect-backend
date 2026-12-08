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
| These tasks are driven by a single system cron job calling:
|   php artisan schedule:run
|
| cPanel is limited to once every 5 minutes, so all tasks use
| everyFiveMinutes() to align with the system trigger.
|
*/

Schedule::command('commission:process --limit=50')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->onOneServer();

Schedule::command('reservations:release-expired')
    ->everyFiveMinutes()
    ->withoutOverlapping(1)
    ->runInBackground();
Schedule::command('razorpay:reconcile --limit=100')->everyFiveMinutes()->withoutOverlapping(15);

// Axis Freecharge: enable only after status API connectivity is verified.
Schedule::command('axispg:reconcile --apply --limit=10')->everyFiveMinutes()->withoutOverlapping(10)->when(fn () => config('services.axispg.reconcile_enabled', false));

// HDFC: enable after both merchant configurations are tested.
Schedule::command('hdfc:reconcile --limit=10')->everyFiveMinutes()->withoutOverlapping(15)->when(fn()=>config('services.hdfc.reconcile_enabled',false));
