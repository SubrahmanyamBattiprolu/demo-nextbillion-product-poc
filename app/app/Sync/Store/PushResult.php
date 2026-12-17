<?php

namespace App\Sync\Store;

final readonly class PushResult
{
    /** @param  ?array<string, mixed>  $responseBody */
    public function __construct(
        public PushOperation $operation,
        public int $httpStatus,
        public ?int $remoteId,
        public ?array $responseBody,
    ) {}

    public function created(): bool
    {
        return $this->operation->created();
    }
}
