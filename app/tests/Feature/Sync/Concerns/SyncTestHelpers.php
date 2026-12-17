<?php

namespace Tests\Feature\Sync\Concerns;

use App\Jobs\SyncProductJob;
use App\Models\IntegrationConfig;
use App\Models\ProductSyncState;
use App\Models\SyncRun;
use App\Sync\Scan\ProductReconciliationService;
use Closure;
use Database\Seeders\MockApiSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

trait SyncTestHelpers
{
    protected IntegrationConfig $config;

    protected function setUpSync(): void
    {
        $this->seed(MockApiSeeder::class);
        $this->config = IntegrationConfig::where('slug', 'mock-erp-to-mock-store')->sole();
    }

    /**
     * Route all HTTP calls to the in-process mock ERP and store APIs.
     * $intercept may return a response (or Http::failedConnection()) to
     * override a request, or null to let it through.
     *
     * @param  (Closure(Request): mixed)|null  $intercept
     */
    protected function fakeApis(?Closure $intercept = null): void
    {
        // Http::fake() stacks callbacks, so register once and swap the interceptor.
        $this->httpIntercept = $intercept;

        if ($this->httpFaked ?? false) {
            return;
        }
        $this->httpFaked = true;

        Http::fake(function (Request $request) {
            if ($this->httpIntercept !== null && ($response = ($this->httpIntercept)($request)) !== null) {
                return $response;
            }

            return $this->forwardToMockApi($request);
        });
    }

    protected ?Closure $httpIntercept = null;

    protected bool $httpFaked = false;

    protected function forwardToMockApi(Request $request): mixed
    {
        $parts = parse_url($request->url());
        $uri = $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
        $method = $request->method();

        $response = $this->json($method, $uri, $method === 'GET' ? [] : $request->data());

        return Http::response($response->getContent(), $response->getStatusCode(), ['Content-Type' => 'application/json']);
    }

    protected static function isErpPage(Request $request, int $page): bool
    {
        return $request->method() === 'GET'
            && str_contains($request->url(), '/api/mock/erp/products?')
            && ($request->data()['page'] ?? null) == $page;
    }

    protected static function isStoreWrite(Request $request): bool
    {
        return str_contains($request->url(), '/api/mock/ecommerce/products') && $request->method() !== 'GET';
    }

    protected function scan(): SyncRun
    {
        return app(ProductReconciliationService::class)->runFullScan($this->config);
    }

    protected function state(string $sku): ProductSyncState
    {
        return ProductSyncState::where('integration_config_id', $this->config->id)->where('sku', $sku)->sole();
    }

    /** Run a job once, the way a worker would, with fake queue interactions for release/fail assertions. */
    protected function runJob(SyncProductJob $job): SyncProductJob
    {
        $job = clone $job;
        $job->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }

    protected function queuedJobFor(string $sku): SyncProductJob
    {
        return Queue::pushed(SyncProductJob::class, fn (SyncProductJob $j) => $j->sku === $sku)->last()
            ?? $this->fail("No job queued for {$sku}");
    }

    /** Run every queued job once, including jobs queued while running, in order. */
    protected function runAllQueuedJobs(): void
    {
        while ($this->jobsRun < ($jobs = Queue::pushed(SyncProductJob::class)->values())->count()) {
            $this->runJob($jobs[$this->jobsRun++]);
        }
    }

    /** Jobs already run by runAllQueuedJobs(); each queued job runs once. */
    protected int $jobsRun = 0;
}
