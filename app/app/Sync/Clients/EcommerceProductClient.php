<?php

namespace App\Sync\Clients;

use App\Sync\Exceptions\PermanentSyncException;
use App\Sync\Exceptions\RetryableSyncException;
use App\Sync\SyncSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Pushes one product to the mock store. Creates and updates fall back to each
 * other so retries are safe:
 *  - create: POST; if the SKU already exists (422 on sku), PUT instead. This
 *    covers a create that timed out on our side but succeeded in the store.
 *  - update: PUT; if the product is gone (404), POST instead.
 * Never retries by itself; the job decides (one attempt per job run).
 */
final class EcommerceProductClient
{
    public function push(string $baseUrl, string $action, string $sku, array $payload, SyncSettings $settings): PushResult
    {
        return match ($action) {
            'create' => $this->create($baseUrl, $sku, $payload, $settings, fallback: true),
            'delete' => $this->archive($baseUrl, $sku, $settings),
            default => $this->update($baseUrl, $sku, $payload, $settings, fallback: true),
        };
    }

    /**
     * Soft deletion for the POC: the store product is set to "archived", not
     * removed, so it can be restored. A product already gone (404) counts as done.
     */
    private function archive(string $baseUrl, string $sku, SyncSettings $settings): PushResult
    {
        $response = $this->send($baseUrl, 'put', 'products/'.rawurlencode($sku), ['status' => 'archived'], $settings);

        if ($response->status() === 404) {
            return new PushResult('already_absent', 404, null, null);
        }

        return $this->result($response, 'archived');
    }

    private function create(string $baseUrl, string $sku, array $payload, SyncSettings $settings, bool $fallback): PushResult
    {
        $response = $this->send($baseUrl, 'post', 'products', ['sku' => $sku, ...$payload], $settings);

        if ($fallback && $response->status() === 422 && $response->json('errors.sku') !== null) {
            $result = $this->update($baseUrl, $sku, $payload, $settings, fallback: false);

            return new PushResult('updated_existing', $result->httpStatus, $result->remoteId, $result->responseBody);
        }

        return $this->result($response, 'created');
    }

    private function update(string $baseUrl, string $sku, array $payload, SyncSettings $settings, bool $fallback): PushResult
    {
        $response = $this->send($baseUrl, 'put', 'products/'.rawurlencode($sku), $payload, $settings);

        if ($fallback && $response->status() === 404) {
            $result = $this->create($baseUrl, $sku, $payload, $settings, fallback: false);

            return new PushResult('created_missing', $result->httpStatus, $result->remoteId, $result->responseBody);
        }

        return $this->result($response, 'updated');
    }

    private function send(string $baseUrl, string $method, string $path, array $data, SyncSettings $settings): Response
    {
        try {
            return Http::baseUrl(rtrim($baseUrl, '/'))
                ->acceptJson()
                ->asJson()
                ->timeout($settings->httpTimeoutSeconds)
                ->connectTimeout($settings->connectTimeoutSeconds)
                ->{$method}($path, $data);
        } catch (ConnectionException $e) {
            throw new RetryableSyncException('Store request failed: '.$e->getMessage(), previous: $e);
        }
    }

    private function result(Response $response, string $operation): PushResult
    {
        $status = $response->status();
        $body = is_array($response->json()) ? $response->json() : null;

        if ($response->successful()) {
            $id = $response->json('data.id');

            return new PushResult($operation, $status, is_int($id) ? $id : null, $body);
        }

        $message = "Store responded HTTP {$status}".(is_string($body['message'] ?? null) ? ': '.$body['message'] : '');

        if ($status === 408 || $status === 429 || $status >= 500) {
            throw new RetryableSyncException($message, $status, $body);
        }

        throw new PermanentSyncException($message, $status, $body);
    }
}
