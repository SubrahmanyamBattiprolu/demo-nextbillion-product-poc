<?php

namespace App\Jobs;

use App\Sync\Webhooks\WebhookSignature;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/**
 * Development only: the mock ERP delivering a signed webhook. Queued so the
 * ERP write does not wait on the receiver; retried like a real ERP would.
 */
class SendMockErpWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public array $event)
    {
        $this->onQueue(config('product_sync.queue'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 15, 60, 300];
    }

    public function handle(): void
    {
        $body = json_encode($this->event, JSON_UNESCAPED_SLASHES);
        $timestamp = time();

        Http::withBody($body, 'application/json')
            ->withHeaders([
                WebhookSignature::TIMESTAMP_HEADER => (string) $timestamp,
                WebhookSignature::SIGNATURE_HEADER => WebhookSignature::sign((string) config('mock_apis.erp_webhooks.secret'), $timestamp, $body),
            ])
            ->acceptJson()
            ->timeout(10)
            ->post((string) config('mock_apis.erp_webhooks.url'))
            ->throw();
    }
}
