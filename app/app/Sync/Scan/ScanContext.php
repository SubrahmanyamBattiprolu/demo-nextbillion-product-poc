<?php

namespace App\Sync\Scan;

use App\Models\IntegrationConfig;
use App\Models\SyncRun;
use App\Sync\Filtering\FilterConfig;
use App\Sync\Hashing\HashConfig;
use App\Sync\SyncSettings;

/** One ERP scan in progress, with the configuration validated when it started. */
final readonly class ScanContext
{
    public function __construct(
        public IntegrationConfig $config,
        public SyncRun $run,
        public SyncSettings $settings,
        public HashConfig $hashConfig,
        public FilterConfig $filterConfig,
    ) {}
}
