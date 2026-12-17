<?php

use App\Console\Commands\DispatchPaymentAlerts;
use App\Console\Commands\PushGoogleCalendar;
use App\Console\Commands\SendCheckinReminders;
use App\Console\Commands\SendTelegramBookingReminders;
use App\Console\Commands\SyncEasterPricingRule;
use App\Console\Commands\SyncExternalCalendars;
use App\Services\Payments\PaymentReconciliationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

if (! config('staging.enabled')) {
    Schedule::command(SendTelegramBookingReminders::class, ['--type' => 'checkin'])
        ->dailyAt(config('apartment.booking.checkin_time'));

    Schedule::command(SendTelegramBookingReminders::class, ['--type' => 'checkout'])
        ->dailyAt(config('apartment.booking.checkout_time'));
}

// Reminds guests to complete the mandatory online check-in if not done yet.
Schedule::command(SendCheckinReminders::class)->dailyAt('09:00');

// Recomputes next year's Easter dates every November, well ahead of the following season.
Schedule::command(SyncEasterPricingRule::class)->yearlyOn(11, 1, '03:00');

if (! config('staging.enabled')) {
    Schedule::command(SyncExternalCalendars::class)->everyFifteenMinutes();
    Schedule::command(PushGoogleCalendar::class)->everyFifteenMinutes();
}

Artisan::command('payments:reconcile', function (PaymentReconciliationService $reconciliation): void {
    $reconciliation->reconcile();
})->purpose('Reconcile verified payment notifications and outstanding attempts');

Schedule::command('payments:reconcile')->everyMinute()->withoutOverlapping(10);

Schedule::command(DispatchPaymentAlerts::class)->everyMinute()->withoutOverlapping(10);
