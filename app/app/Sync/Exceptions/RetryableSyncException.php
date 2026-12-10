<?php

namespace App\Sync\Exceptions;

/** Timeout, connection failure, 408, 429 or 5xx: worth retrying with backoff. */
final class RetryableSyncException extends SyncPushException {}
