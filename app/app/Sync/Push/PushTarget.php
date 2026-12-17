<?php

namespace App\Sync\Push;

use App\Jobs\SyncProductJob;
use App\Models\ProductSyncState;

/** Identifies the product a SyncProductJob pushes, and the run it reports to. */
final readonly class PushTarget
{
    public function __construct(
        public int $integrationConfigId,
        public string $sku,
        public int $syncRunId,
        /** Push even if unchanged (after a lost lease the store may hold an older write). */
        public bool $forcePush = false,
    ) {}

    /** The product's state, locked. Call inside a transaction. */
    public function lockState(): ?ProductSyncState
    {
        return ProductSyncState::forProduct($this->integrationConfigId, $this->sku)->lockForUpdate()->first();
    }

    /** A new job for this product's latest state. */
    public function newJob(ProductSyncState $state, ?int $syncRunId = null, bool $forcePush = false): SyncProductJob
    {
        return new SyncProductJob($this->integrationConfigId, $this->sku, $state->desired_version, $syncRunId ?? $this->syncRunId, $forcePush);
    }
}
