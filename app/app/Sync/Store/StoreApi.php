<?php

namespace App\Sync\Store;

use App\Models\IntegrationConfig;
use App\Sync\Http\ApiRequest;
use App\Sync\Http\ApiRequestSender;
use App\Sync\SyncSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Requests to the mock store API, for any resource. Returns raw responses;
 * StoreResourceWriter interprets the writes. Reads are retried; writes are one
 * attempt each. Every method throws ConnectionException when the store cannot
 * be reached.
 */
final class StoreApi
{
    public function __construct(private readonly ApiRequestSender $sender) {}

    /**
     * @param  array<string, mixed>  $filters
     *
     * @throws ConnectionException
     */
    public function list(IntegrationConfig $config, StoreResource $resource, int $page, SyncSettings $settings, array $filters = []): Response
    {
        return $this->get($config, $resource->value, [...$filters, 'page' => $page, 'per_page' => $settings->pageSize], $settings);
    }

    /** @throws ConnectionException */
    public function find(IntegrationConfig $config, StoreResource $resource, string $key, SyncSettings $settings): Response
    {
        return $this->get($config, $this->recordPath($resource, $key), [], $settings);
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws ConnectionException
     */
    public function create(IntegrationConfig $config, StoreResource $resource, array $body, SyncSettings $settings): Response
    {
        return $this->sender->send(ApiRequest::post($config->ecommerce_base_url, $resource->value, $body), $settings);
    }

    /**
     * @param  array<string, mixed>  $body  fields to change
     *
     * @throws ConnectionException
     */
    public function update(IntegrationConfig $config, StoreResource $resource, string $key, array $body, SyncSettings $settings): Response
    {
        return $this->sender->send(ApiRequest::put($config->ecommerce_base_url, $this->recordPath($resource, $key), $body), $settings);
    }

    /** @param  array<string, mixed>  $query */
    private function get(IntegrationConfig $config, string $path, array $query, SyncSettings $settings): Response
    {
        return $this->sender->sendWithRetries(ApiRequest::get($config->ecommerce_base_url, $path, $query), $settings);
    }

    private function recordPath(StoreResource $resource, string $key): string
    {
        return $resource->value.'/'.rawurlencode($key);
    }
}
