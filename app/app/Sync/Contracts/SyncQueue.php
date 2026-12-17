<?php

namespace App\Sync\Contracts;

use App\Jobs\SyncProductJob;

/**
 * Queues background sync work. Selected by config('product_sync.drivers.queue').
 *
 * To move between Laravel queue backends (database, Redis, SQS, RabbitMQ, …)
 * set PRODUCT_SYNC_QUEUE_CONNECTION instead; a new implementation is only
 * needed to hand work to something that is not a Laravel queue.
 *
 * Call it after the transaction that recorded the work has committed.
 */
interface SyncQueue
{
    public function pushProduct(SyncProductJob $job): void;

    public function pushWebhookEvent(int $webhookEventId): void;
}
