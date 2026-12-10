<?php

namespace App\Sync\Exceptions;

use RuntimeException;
use Throwable;

/** A push to the store failed. See RetryableSyncException and PermanentSyncException. */
abstract class SyncPushException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?array $responseBody = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
