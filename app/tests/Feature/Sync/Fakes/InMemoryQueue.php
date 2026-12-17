<?php

namespace Tests\Feature\Sync\Fakes;

use App\Jobs\SyncProductJob;
use App\Sync\Contracts\SyncQueue;

final class InMemoryQueue implements SyncQueue
{
    /** @var list<SyncProductJob> */
    public array $products = [];

    /** @var list<int> */
    public array $webhookEvents = [];

    public function pushProduct(SyncProductJob $job): void
    {
        $this->products[] = $job;
    }

    public function pushWebhookEvent(int $webhookEventId): void
    {
        $this->webhookEvents[] = $webhookEventId;
    }
}
