<?php

namespace App\Sync\Push;

use App\Enums\SyncAction;

/** A lease on one product, and the version of its data being pushed. */
final readonly class PushClaim
{
    /** @param  array<string, mixed>  $product  ERP product data */
    public function __construct(
        public string $token,
        public int $version,
        public string $hash,
        public array $product,
        public SyncAction $action,
        public ?int $deletionRunId = null,
    ) {}
}
