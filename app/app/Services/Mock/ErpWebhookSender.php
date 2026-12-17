<?php

namespace App\Services\Mock;

use App\Sync\Webhooks\WebhookSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\RequestException;

/** Development only: delivers a signed webhook the way the ERP would. */
final class ErpWebhookSender
{
    public function __construct(private readonly HttpFactory $http) {}

    /**
     * @param  array<string, mixed>  $event
     *
     * @throws ConnectionException
     * @throws RequestException when the receiver answers with an error status
     */
    public function send(array $event): void
    {
        $body = json_encode($event, JSON_UNESCAPED_SLASHES);
        $timestamp = time();

        $this->http->withBody($body, 'application/json')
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
