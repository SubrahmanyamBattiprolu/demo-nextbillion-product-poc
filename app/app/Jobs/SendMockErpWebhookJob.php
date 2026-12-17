<?php

namespace App\Jobs;

use App\Services\Mock\ErpWebhookSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Development only: the mock ERP delivering a signed webhook. Queued so the
 * ERP write does not wait on the receiver; retried like a real ERP would.
 */
class SendMockErpWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @param  array<string, mixed>  $event */
    public function __construct(public array $event)
    {
        $this->onQueue(config('product_sync.queue'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15, 60, 300];
    }

    public function handle(ErpWebhookSender $sender): void
    {
        $sender->send($this->event);
    }
}
