<?php

namespace App\Providers;

use App\Services\DummyJson\DummyJsonApi;
use App\Services\DummyJson\DummyJsonExporter;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * Only services that need configuration values are bound here; the sync
     * contracts are bound in SyncServiceProvider. The container builds every
     * other class by itself.
     */
    public function register(): void
    {
        $this->app->singleton(DummyJsonApi::class, fn (Application $app) => new DummyJsonApi(
            $app->make(HttpFactory::class),
            (string) config('services.dummyjson.base_url'),
            (int) config('services.dummyjson.page_size'),
        ));

        $this->app->singleton(DummyJsonExporter::class, fn (Application $app) => new DummyJsonExporter(
            $app->make(DummyJsonApi::class),
            $app->make(FilesystemFactory::class),
            (string) config('services.dummyjson.disk'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
