<?php

namespace App\Providers;

use App\Sync\Contracts\ErpProductSource;
use App\Sync\Contracts\StoreProductDestination;
use App\Sync\Contracts\SyncQueue;
use App\Sync\Exceptions\InvalidSyncConfiguration;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/** Binds the sync contracts to the drivers selected in config/product_sync.php. */
class SyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->bindDriver(ErpProductSource::class, 'erp');
        $this->bindDriver(StoreProductDestination::class, 'store');
        $this->bindDriver(SyncQueue::class, 'queue');
    }

    /** @param  class-string  $contract */
    private function bindDriver(string $contract, string $type): void
    {
        $this->app->bind($contract, function (Application $app) use ($contract, $type) {
            $driver = (string) config("product_sync.drivers.{$type}");
            $class = config("product_sync.available.{$type}")[$driver] ?? null;

            if ($class === null) {
                throw new InvalidSyncConfiguration(["drivers.{$type}: unknown driver \"{$driver}\""]);
            }
            if (! is_a($class, $contract, true)) {
                throw new InvalidSyncConfiguration(["available.{$type}.{$driver}: {$class} must implement {$contract}"]);
            }

            return $app->make($class);
        });
    }
}
