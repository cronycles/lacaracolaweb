<?php

use App\Http\Controllers\CalendarExportController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/calendar/export.ics', CalendarExportController::class)->name('calendar.export');
Route::get('/calendar/export', CalendarExportController::class)->name('calendar.export.legacy');
Route::get('/calendar/{token}/export.ics', CalendarExportController::class)->name('calendar.export.tokenized');
Route::post('/telegram/webhook/{secret}', [TelegramWebhookController::class, 'handle']);
Route::post('/stripe/webhook', StripeWebhookController::class)->name('stripe.webhook');
