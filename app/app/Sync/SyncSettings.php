<?php

namespace App\Sync;

use App\Models\IntegrationConfig;

/**
 * Effective sync settings for one integration: config/product_sync.php,
 * overridden by integration_configs.settings (page_size, timeout_seconds,
 * max_attempts). Values are clamped so that
 *     HTTP timeout < job timeout < lease duration
 * always holds, whatever the configuration says.
 */
final class SyncSettings
{
    private function __construct(
        public readonly int $pageSize,
        public readonly int $pageAttempts,
        public readonly int $pageRetryBaseMs,
        public readonly int $httpTimeoutSeconds,
        public readonly int $connectTimeoutSeconds,
        public readonly int $maxAttempts,
        public readonly int $backoffBaseSeconds,
        public readonly int $backoffMaxSeconds,
        public readonly int $jobTimeoutSeconds,
        public readonly int $leaseSeconds,
        public readonly int $leaseWaitSeconds,
        public readonly bool $deletionEnabled,
        public readonly int $deletionMaxCount,
        public readonly int $deletionMaxPercent,
        public readonly int $maxRetryRounds,
    ) {}

    public static function for(?IntegrationConfig $config = null): self
    {
        $settings = $config?->settings ?? [];
        $int = fn (mixed $value, int $default, int $min, int $max) => is_int($value) ? max($min, min($max, $value)) : $default;

        $jobTimeout = max(10, (int) config('product_sync.job.timeout_seconds'));
        // Leave at least 5 seconds of the job timeout for database work.
        $maxHttp = max(1, intdiv($jobTimeout - 5, 2));
        $connect = max(1, min((int) config('product_sync.http.connect_timeout_seconds'), $maxHttp));
        $http = $int($settings['timeout_seconds'] ?? null, (int) config('product_sync.http.timeout_seconds'), 1, $maxHttp);

        return new self(
            pageSize: $int($settings['page_size'] ?? null, (int) config('product_sync.erp.default_page_size'), 1, (int) config('product_sync.erp.max_page_size')),
            pageAttempts: max(1, (int) config('product_sync.erp.page_attempts')),
            pageRetryBaseMs: max(0, (int) config('product_sync.erp.page_retry_base_ms')),
            httpTimeoutSeconds: min($http, $maxHttp),
            connectTimeoutSeconds: $connect,
            maxAttempts: $int($settings['max_attempts'] ?? null, (int) config('product_sync.job.max_attempts'), 1, 20),
            backoffBaseSeconds: max(1, (int) config('product_sync.job.backoff_base_seconds')),
            backoffMaxSeconds: max(1, (int) config('product_sync.job.backoff_max_seconds')),
            jobTimeoutSeconds: $jobTimeout,
            leaseSeconds: max($jobTimeout * 2, (int) config('product_sync.job.lease_seconds')),
            leaseWaitSeconds: max(1, (int) config('product_sync.job.lease_wait_seconds')),
            deletionEnabled: is_bool($settings['deletion']['enabled'] ?? null) ? $settings['deletion']['enabled'] : (bool) config('product_sync.deletion.enabled'),
            deletionMaxCount: $int($settings['deletion']['max_count'] ?? null, (int) config('product_sync.deletion.max_count'), 0, PHP_INT_MAX),
            deletionMaxPercent: $int($settings['deletion']['max_percent'] ?? null, (int) config('product_sync.deletion.max_percent'), 0, 100),
            maxRetryRounds: $int($settings['max_retry_rounds'] ?? null, max(0, (int) config('product_sync.retry.max_automatic_rounds')), 0, 100),
        );
    }

    /**
     * True when deleting $candidates of $inScope synced products exceeds the
     * threshold: more than max_count, or more than max_percent of $inScope.
     */
    public function deletionThresholdExceeded(int $candidates, int $inScope): bool
    {
        if ($candidates > $this->deletionMaxCount) {
            return true;
        }

        return $inScope > 0 && $candidates * 100 > $this->deletionMaxPercent * $inScope;
    }

    /** Delay before retry after the $failures-th failure: base * 2^(failures-1), capped. */
    public function backoffSeconds(int $failures): int
    {
        $exponent = max(0, min($failures - 1, 30));

        return (int) min($this->backoffMaxSeconds, $this->backoffBaseSeconds * (2 ** $exponent));
    }
}
