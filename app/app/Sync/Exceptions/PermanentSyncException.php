<?php

namespace App\Sync\Exceptions;

/** Any other 4xx (e.g. validation): retrying the same data will not help. */
final class PermanentSyncException extends SyncPushException {}
