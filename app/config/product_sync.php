<?php

use App\Sync\Erp\ErpProductClient;
use App\Sync\Queue\LaravelSyncQueue;
use App\Sync\Store\EcommerceProductClient;

/*
|--------------------------------------------------------------------------
| Product sync (ERP → eCommerce)
|--------------------------------------------------------------------------
|
| Integration settings (integration_configs.settings) override: page_size,
| timeout_seconds (HTTP) and max_attempts. Everything else is set here.
|
| Timing invariant, enforced by App\Sync\SyncSettings:
|   HTTP timeout < job timeout < lease duration
| so a job's HTTP request can never still be in flight when its lease expires
| and another job takes the product over.
|
*/

return [

    /*
     | The systems the sync talks to. Each driver name below is a key of the
     | matching list under "available". To add one, write a class that implements
     | the interface, list it, and select it in .env.
     */
    'drivers' => [
        'erp' => env('PRODUCT_SYNC_ERP_DRIVER', 'mock'),
        'store' => env('PRODUCT_SYNC_STORE_DRIVER', 'mock'),
        'queue' => env('PRODUCT_SYNC_QUEUE_DRIVER', 'laravel'),
    ],

    'available' => [
        // App\Sync\Contracts\ErpProductSource
        'erp' => [
            'mock' => ErpProductClient::class,
        ],
        // App\Sync\Contracts\StoreProductDestination
        'store' => [
            'mock' => EcommerceProductClient::class,
        ],
        // App\Sync\Contracts\SyncQueue
        'queue' => [
            'laravel' => LaravelSyncQueue::class,
        ],
    ],

    // Laravel queue connection (config/queue.php) for sync jobs; null = QUEUE_CONNECTION.
    'queue_connection' => env('PRODUCT_SYNC_QUEUE_CONNECTION'),

    // Queue name for sync jobs on that connection.
    'queue' => env('PRODUCT_SYNC_QUEUE', 'default'),

    'erp' => [
        'default_page_size' => 50,
        'max_page_size' => 100,
        // Each page request is tried this many times (timeouts, 5xx, 429) before the scan fails.
        'page_attempts' => 3,
        // Delay before retry n is base * 2^(n-1) milliseconds.
        'page_retry_base_ms' => 500,
    ],

    'http' => [
        'timeout_seconds' => 10,
        'connect_timeout_seconds' => 5,
    ],

    'job' => [
        // Failed pushes per product before it is marked failed (timeouts, 5xx, 429).
        'max_attempts' => 5,
        // Delay before retry n is min(base * 2^(n-1), max) seconds: 10, 20, 40, 80, ...
        'backoff_base_seconds' => 10,
        'backoff_max_seconds' => 600,
        // Worker kills the job after this long (needs pcntl, installed in the app image).
        'timeout_seconds' => 60,
        // A claimed product is locked to one job for this long.
        'lease_seconds' => 300,
        // How long a job waits before trying again when another job holds the product.
        'lease_wait_seconds' => 15,
        // Unexpected exceptions (bugs, database errors) are retried this many times.
        'max_exceptions' => 3,
        // Hard stop for a job, including time spent waiting for a lease.
        'retry_until_minutes' => 720,
    ],

    'scan' => [
        // A running scan without a heartbeat for this long is treated as abandoned.
        'heartbeat_stale_minutes' => 15,
    ],

    /*
     | Absence-based deletion, evaluated only after a completed, fully validated
     | full scan. Products missing from that scan are archived in the store and
     | tombstoned locally. If the candidates exceed max_count, or max_percent of
     | the products this integration has synced, the run is set to
     | deletion_review and a report is written instead; nothing is deleted.
     | Integration settings may override these under settings.deletion.
     */
    'deletion' => [
        'enabled' => (bool) env('PRODUCT_SYNC_DELETION_ENABLED', true),
        'max_count' => 10,
        'max_percent' => 20,
        // Reports are written to this disk and directory (storage/app/private/sync-reports).
        'report_disk' => 'local',
        'report_directory' => 'sync-reports',
    ],

    'schedule' => [
        'enabled' => (bool) env('PRODUCT_SYNC_SCHEDULE_ENABLED', true),
        // Full scans are the safety net (absence-based deletion, missed events);
        // incremental sync and webhooks carry day-to-day changes.
        'reconcile_cron' => env('PRODUCT_SYNC_RECONCILE_CRON', '0 * * * *'),
        'incremental_cron' => env('PRODUCT_SYNC_INCREMENTAL_CRON', '*/5 * * * *'),
        'retry_cron' => env('PRODUCT_SYNC_RETRY_CRON', '5 * * * *'),
    ],

    'incremental' => [
        // Each run re-reads changes this far before the saved cursor, to catch
        // ERP writes that committed late or clock differences. Re-reading is
        // harmless: unchanged hashes do nothing.
        'overlap_seconds' => 120,
        // Safety stop for a feed that never ends.
        'max_pages' => 1000,
        // Explicit deletions from one incremental run use the normal deletion
        // threshold (deletion.max_count / max_percent).
    ],

    'webhooks' => [
        // Signed requests older or newer than this are rejected (replay protection).
        'tolerance_seconds' => 300,
        // Webhook deletions are limited per integration within this window, using
        // deletion.max_count / max_percent. Beyond it, deletions are held for review.
        'deletion_window_minutes' => 60,
        'max_attempts' => 5,
    ],

    // A product marked queued for longer than this is assumed to have lost its job.
    /*
     | Automatic retries of a failed product. A failed product is re-queued
     | automatically (scheduled retry-failed, full scans after the cooldown,
     | the deletion step) at most max_automatic_rounds times. After that, or at
     | once when the store rejects it permanently (4xx other than 408/429), it
     | stays failed until its ERP data changes or someone runs
     | `product-sync:retry-failed --force`. A successful push resets the count.
     | Integration settings may override it with max_retry_rounds (0 to 100).
     */
    'retry' => [
        'max_automatic_rounds' => (int) env('PRODUCT_SYNC_MAX_RETRY_ROUNDS', 3),
    ],

    'queued_stale_minutes' => 30,

    // A product that exhausted its retries is queued again by a later scan only
    // after this long, unless its source data changes first.
    'failed_cooldown_minutes' => 60,

];
