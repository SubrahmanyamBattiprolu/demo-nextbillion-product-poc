<?php

namespace App\Sync\Queue;

use App\Jobs\ProcessErpWebhookJob;
use App\Jobs\SyncProductJob;
use App\Sync\Contracts\SyncQueue;

/** Uses Laravel's queue; the jobs pick their own connection and queue from config. */
final class LaravelSyncQueue implements SyncQueue
{
    public function pushProduct(SyncProductJob $job): void
    {
        dispatch($job);
    }

    public function pushWebhookEvent(int $webhookEventId): void
    {
        ProcessErpWebhookJob::dispatch($webhookEventId);
    }
}
