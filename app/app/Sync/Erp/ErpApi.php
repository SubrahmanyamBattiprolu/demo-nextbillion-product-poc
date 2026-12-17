<?php

namespace App\Sync\Erp;

use App\Models\IntegrationConfig;
use App\Sync\Http\ApiRequest;
use App\Sync\Http\ApiRequestSender;
use App\Sync\SyncSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Requests to the mock ERP API, for any resource. Returns raw responses;
 * ErpResourceReader interprets the reads. Reads are retried; writes are one
 * attempt each, because repeating one may not be safe. Every method throws
 * ConnectionException when the ERP cannot be reached.
 */
final class ErpApi
{
    public function __construct(private readonly ApiRequestSender $sender) {}

    /**
     * @param  array<string, mixed>  $filters
     *
     * @throws ConnectionException
     */
    public function list(IntegrationConfig $config, ErpResource $resource, int $page, SyncSettings $settings, array $filters = []): Response
    {
        return $this->get($config, $resource->value, [...$filters, 'page' => $page, 'per_page' => $settings->pageSize], $settings);
    }

    /**
     * One page of the change feed after $after (null = from the start).
     *
     * @throws ConnectionException
     */
    public function changes(IntegrationConfig $config, ErpResource $resource, ?ErpCursor $after, SyncSettings $settings): Response
    {
        $query = ['limit' => $settings->pageSize];
        if ($after !== null) {
            $query['updated_after'] = $after->updatedAt->toIso8601String();
            $query['after_id'] = $after->id;
        }

        return $this->get($config, "{$resource->value}/changes", $query, $settings);
    }

    /**
     * @param  array<string, mixed>  $query
     *
     * @throws ConnectionException
     */
    public function find(IntegrationConfig $config, ErpResource $resource, string $key, SyncSettings $settings, array $query = []): Response
    {
        return $this->get($config, $this->recordPath($resource, $key), $query, $settings);
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws ConnectionException
     */
    public function create(IntegrationConfig $config, ErpResource $resource, array $body, SyncSettings $settings): Response
    {
        return $this->sender->send(ApiRequest::post($config->erp_base_url, $resource->value, $body), $settings);
    }

    /**
     * @param  array<string, mixed>  $body  fields to change
     *
     * @throws ConnectionException
     */
    public function update(IntegrationConfig $config, ErpResource $resource, string $key, array $body, SyncSettings $settings): Response
    {
        return $this->sender->send(ApiRequest::put($config->erp_base_url, $this->recordPath($resource, $key), $body), $settings);
    }

    /** @param  array<string, mixed>  $query */
    private function get(IntegrationConfig $config, string $path, array $query, SyncSettings $settings): Response
    {
        return $this->sender->sendWithRetries(ApiRequest::get($config->erp_base_url, $path, $query), $settings);
    }

    private function recordPath(ErpResource $resource, string $key): string
    {
        return $resource->value.'/'.rawurlencode($key);
    }
}
