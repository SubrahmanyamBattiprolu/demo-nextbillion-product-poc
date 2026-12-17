<?php

namespace Tests\Feature\Sync;

use App\Models\IntegrationConfig;
use App\Sync\Erp\ErpApi;
use App\Sync\Erp\ErpResource;
use App\Sync\Erp\ErpResourceReader;
use App\Sync\Exceptions\ErpScanException;
use App\Sync\Store\StoreApi;
use App\Sync\Store\StoreResource;
use App\Sync\SyncSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Sync\Fakes\OrderRules;
use Tests\TestCase;

/** The request layer does not depend on products. */
class ResourceRequestsTest extends TestCase
{
    private IntegrationConfig $config;

    private SyncSettings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->config = new IntegrationConfig(['erp_base_url' => 'http://erp.test', 'ecommerce_base_url' => 'http://store.test']);
        $this->settings = SyncSettings::for($this->config);
    }

    /** @return array<string, array{class-string, ErpResource|StoreResource, string}> */
    public static function apis(): array
    {
        return [
            'erp' => [ErpApi::class, ErpResource::Products, 'http://erp.test'],
            'store' => [StoreApi::class, StoreResource::Products, 'http://store.test'],
        ];
    }

    /** @param  class-string  $class */
    #[DataProvider('apis')]
    public function test_requests(string $class, ErpResource|StoreResource $resource, string $base): void
    {
        Http::fake(['*' => Http::response([])]);
        $api = app($class);

        $api->list($this->config, $resource, 2, $this->settings, ['status' => 'active']);
        $api->find($this->config, $resource, 'A/1', $this->settings);
        $api->create($this->config, $resource, ['x' => 1], $this->settings);
        $api->update($this->config, $resource, 'A/1', ['x' => 2], $this->settings);

        $sent = Http::recorded()->map(fn (array $pair) => $pair[0]->method().' '.$pair[0]->url())->all();
        $this->assertSame([
            "GET {$base}/products?status=active&page=2&per_page={$this->settings->pageSize}",
            "GET {$base}/products/A%2F1",
            "POST {$base}/products",
            "PUT {$base}/products/A%2F1",
        ], $sent);
    }

    /** @param  class-string  $class */
    #[DataProvider('apis')]
    public function test_writes_are_not_repeated(string $class, ErpResource|StoreResource $resource, string $base): void
    {
        Http::fake(['*' => Http::response(status: 503)]);

        app($class)->create($this->config, $resource, [], $this->settings);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === "{$base}/products");
    }

    public function test_any_resource_is_read_with_its_own_rules(): void
    {
        $this->fakePage([['id' => 1, 'number' => 'SO-1'], ['id' => 2, 'number' => 'SO-2']]);

        $page = app(ErpResourceReader::class)->page($this->config, ErpResource::Products, new OrderRules, 1, $this->settings);

        $this->assertSame(['SO-1', 'SO-2'], array_column($page->records, 'number'));
    }

    public function test_changes_are_grouped_by_the_key_of_the_resource(): void
    {
        $last = ['updated_at' => '2026-12-01T00:00:02+00:00', 'id' => 2];
        Http::fake(['*' => Http::response([
            'data' => [
                ['id' => 1, 'number' => 'SO-1', 'updated_at' => '2026-12-01T00:00:01+00:00'],
                ['number' => 'SO-2', 'deleted_at' => '2026-12-01T00:00:02+00:00', ...$last],
            ],
            'meta' => ['has_more' => false, 'next_cursor' => $last],
        ])]);

        $page = app(ErpResourceReader::class)->changes($this->config, ErpResource::Products, new OrderRules, null, 1, $this->settings);

        $this->assertSame(['SO-1'], array_column($page->present, 'number'));
        $this->assertSame(['SO-2'], array_keys($page->deleted));
    }

    public function test_errors_name_the_resource(): void
    {
        $this->fakePage([['id' => 1, 'number' => 'SO-1'], ['id' => 2]]);

        $this->expectException(ErpScanException::class);
        $this->expectExceptionMessage('ERP page 1: order 1: number is missing');
        app(ErpResourceReader::class)->page($this->config, ErpResource::Products, new OrderRules, 1, $this->settings);
    }

    /** @param  list<array<string, mixed>>  $records */
    private function fakePage(array $records): void
    {
        Http::fake(fn (Request $r) => Http::response([
            'data' => $records,
            'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $this->settings->pageSize, 'total' => count($records)],
        ]));
    }
}
