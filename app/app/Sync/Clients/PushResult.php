<?php

namespace App\Sync\Clients;

final class PushResult
{
    public function __construct(
        /** created | updated | created_missing (update fell back to create) | updated_existing (create fell back to update) | archived | already_absent */
        public readonly string $operation,
        public readonly int $httpStatus,
        public readonly ?int $remoteId,
        public readonly ?array $responseBody,
    ) {}

    public function created(): bool
    {
        return $this->operation === 'created' || $this->operation === 'created_missing';
    }
}
