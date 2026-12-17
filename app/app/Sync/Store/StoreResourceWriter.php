<?php

namespace App\Sync\Store;

use App\Models\IntegrationConfig;
use App\Sync\Exceptions\PermanentSyncException;
use App\Sync\Exceptions\RetryableSyncException;
use App\Sync\SyncSettings;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Writes one record of any store resource. Creates and updates fall back to
 * each other so retries are safe:
 *  - create: POST; if the key already exists (422 on the key field), PUT
 *    instead. This covers a create that timed out on our side but succeeded in
 *    the store.
 *  - update: PUT; if the record is gone (404), POST instead.
 * Never retries by itself; the job decides (one attempt per job run).
 *
 * Every method throws RetryableSyncException or PermanentSyncException when the
 * write failed.
 */
final class StoreResourceWriter
{
    public function __construct(private readonly StoreApi $api) {}

    /** @param  array<string, mixed>  $payload  without the key field */
    public function create(IntegrationConfig $config, StoreResource $resource, string $key, array $payload, SyncSettings $settings): PushResult
    {
        $response = $this->post($config, $resource, $key, $payload, $settings);

        if ($response->status() === 422 && $response->json("errors.{$resource->keyField()}") !== null) {
            return $this->result($this->put($config, $resource, $key, $payload, $settings), PushOperation::UpdatedExisting);
        }

        return $this->result($response, PushOperation::Created);
    }

    /** @param  array<string, mixed>  $payload  without the key field */
    public function update(IntegrationConfig $config, StoreResource $resource, string $key, array $payload, SyncSettings $settings): PushResult
    {
        $response = $this->put($config, $resource, $key, $payload, $settings);

        if ($response->status() === 404) {
            return $this->result($this->post($config, $resource, $key, $payload, $settings), PushOperation::CreatedMissing);
        }

        return $this->result($response, PushOperation::Updated);
    }

    /**
     * Archive a record by updating it. One already gone (404) counts as done.
     *
     * @param  array<string, mixed>  $payload  the fields that mark it archived
     */
    public function archive(IntegrationConfig $config, StoreResource $resource, string $key, array $payload, SyncSettings $settings): PushResult
    {
        $response = $this->put($config, $resource, $key, $payload, $settings);

        if ($response->status() === 404) {
            return new PushResult(PushOperation::AlreadyAbsent, 404, null, null);
        }

        return $this->result($response, PushOperation::Archived);
    }

    /** @param  array<string, mixed>  $payload */
    private function post(IntegrationConfig $config, StoreResource $resource, string $key, array $payload, SyncSettings $settings): Response
    {
        return $this->send(fn () => $this->api->create($config, $resource, [$resource->keyField() => $key, ...$payload], $settings));
    }

    /** @param  array<string, mixed>  $payload */
    private function put(IntegrationConfig $config, StoreResource $resource, string $key, array $payload, SyncSettings $settings): Response
    {
        return $this->send(fn () => $this->api->update($config, $resource, $key, $payload, $settings));
    }

    /**
     * @param  Closure(): Response  $request
     *
     * @throws RetryableSyncException when the store cannot be reached
     */
    private function send(Closure $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $e) {
            throw new RetryableSyncException('Store request failed: '.$e->getMessage(), previous: $e);
        }
    }

    /**
     * @throws RetryableSyncException
     * @throws PermanentSyncException
     */
    private function result(Response $response, PushOperation $operation): PushResult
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
