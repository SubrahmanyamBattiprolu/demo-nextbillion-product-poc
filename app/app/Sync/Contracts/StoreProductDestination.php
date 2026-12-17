<?php

namespace App\Sync\Contracts;

use App\Enums\SyncAction;
use App\Models\IntegrationConfig;
use App\Sync\Exceptions\PermanentSyncException;
use App\Sync\Exceptions\RetryableSyncException;
use App\Sync\Store\PushResult;
use App\Sync\SyncSettings;

/**
 * Writes products to an eCommerce store. Selected by
 * config('product_sync.drivers.store').
 */
interface StoreProductDestination
{
    /**
     * The data push() sends for this action, in the store's own format. It is
     * also written to the sync log, so it must not contain secrets.
     *
     * @param  SyncAction  $action  Create, Update or Delete
     * @param  array<string, mixed>  $product  see ErpProductSource for the format
     * @return array<string, mixed>
     */
    public function payload(SyncAction $action, array $product): array;

    /**
     * Make one attempt; the caller schedules retries. The same push may be
     * repeated, so it must be safe to run twice: creating a product that exists
     * updates it, updating a missing one creates it, and deleting a missing one
     * succeeds. A deleted product must be restorable by a later create.
     *
     * The request must end within $settings->httpTimeoutSeconds, or another job
     * may take the product over while it is still in flight.
     *
     * @param  SyncAction  $action  Create, Update or Delete
     * @param  array<string, mixed>  $payload  from payload()
     *
     * @throws RetryableSyncException worth retrying (timeout, rate limit, server error)
     * @throws PermanentSyncException the store rejected the data
     */
    public function push(IntegrationConfig $config, SyncAction $action, string $sku, array $payload, SyncSettings $settings): PushResult;
}
