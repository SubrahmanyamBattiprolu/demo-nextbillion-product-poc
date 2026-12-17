<?php

namespace App\Jobs;

use App\Sync\Exceptions\UnprocessableWebhookEvent;
use App\Sync\Webhooks\ErpWebhookProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Processes one stored ERP webhook event; see ErpWebhookProcessor. */
class ProcessErpWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout = 60;

    public function __construct(public int $webhookEventId)
    {
        $this->tries = (int) config('product_sync.webhooks.max_attempts');
        $this->onConnection(config('product_sync.queue_connection'));
        $this->onQueue(config('product_sync.queue'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 60, 120];
    }

    public function handle(ErpWebhookProcessor $processor): void
    {
        try {
            $processor->process($this->webhookEventId);
        } catch (UnprocessableWebhookEvent $e) {
            $this->fail($e); // do not retry
        }
    }

    public function failed(?Throwable $e): void
    {
        // The queue calls failed() without injecting dependencies.
        app(ErpWebhookProcessor::class)->markFailed($this->webhookEventId, (string) $e?->getMessage());
    }
}
