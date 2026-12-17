<?php

namespace App\Sync\Store;

use App\Enums\EcommerceProductStatus;
use App\Enums\SyncAction;
use App\Models\IntegrationConfig;
use App\Sync\Contracts\StoreProductDestination;
use App\Sync\SyncSettings;
use InvalidArgumentException;

/** Pushes products to the mock store, see StoreResourceWriter for how. */
final class EcommerceProductClient implements StoreProductDestination
{
    public function __construct(
        private readonly StoreResourceWriter $writer,
        private readonly EcommerceProductMapper $mapper,
    ) {}

    public function payload(SyncAction $action, array $product): array
    {
        // Soft deletion for the POC: the store product is set to "archived",
        // not removed, so it can be restored.
        return $action === SyncAction::Delete
            ? ['status' => EcommerceProductStatus::Archived->value]
            : $this->mapper->fromErp($product);
    }

    public function push(IntegrationConfig $config, SyncAction $action, string $sku, array $payload, SyncSettings $settings): PushResult
    {
        return match ($action) {
            SyncAction::Create => $this->writer->create($config, StoreResource::Products, $sku, $payload, $settings),
            SyncAction::Update => $this->writer->update($config, StoreResource::Products, $sku, $payload, $settings),
            SyncAction::Delete => $this->writer->archive($config, StoreResource::Products, $sku, $payload, $settings),
            SyncAction::Skip => throw new InvalidArgumentException('A skipped product is not pushed.'),
        };
    }
}
