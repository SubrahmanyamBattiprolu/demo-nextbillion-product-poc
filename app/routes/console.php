<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Product sync schedule (Laravel 13: defined here, run by `php artisan schedule:work`
| or a cron entry calling `php artisan schedule:run` every minute).
| Overlap and multi-server locks use the cache store (database).
*/
if (config('product_sync.schedule.enabled')) {
    Schedule::command('product-sync:reconcile')
        ->cron(config('product_sync.schedule.reconcile_cron'))
        ->withoutOverlapping(60)
        ->onOneServer();

    Schedule::command('product-sync:incremental')
        ->cron(config('product_sync.schedule.incremental_cron'))
        ->withoutOverlapping(15)
        ->onOneServer();

    // Webhook events whose processing failed or got stuck.
    Schedule::command('product-sync:replay-webhooks')
        ->cron(config('product_sync.schedule.retry_cron'))
        ->withoutOverlapping(30)
        ->onOneServer();

    Schedule::command('product-sync:retry-failed')
        ->cron(config('product_sync.schedule.retry_cron'))
        ->withoutOverlapping(30)
        ->onOneServer();
}
