<?php

namespace Tests\Feature\Sync\Fakes;

use App\Enums\SyncAction;
use App\Models\IntegrationConfig;
use App\Sync\Contracts\StoreProductDestination;
use App\Sync\Store\PushOperation;
use App\Sync\Store\PushResult;
use App\Sync\SyncSettings;

/** A store with its own payload format and no HTTP API. */
final class InMemoryStore implements StoreProductDestination
{
    /** @var array<string, array<string, mixed>> SKU => last payload */
    public array $products = [];

    public function payload(SyncAction $action, array $product): array
    {
        return ['label' => $product['name']];
    }

    public function push(IntegrationConfig $config, SyncAction $action, string $sku, array $payload, SyncSettings $settings): PushResult
    {
        $this->products[$sku] = $payload;

        return new PushResult(PushOperation::Created, 201, 7, null);
    }
}
