<?php

namespace App\Sync\Exceptions;

use App\Models\SyncRun;
use RuntimeException;

final class ScanAlreadyRunning extends RuntimeException
{
    public function __construct(public readonly SyncRun $activeRun)
    {
        parent::__construct("A scan is already running for this integration (run {$activeRun->uuid}).");
    }
}
