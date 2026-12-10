<?php

namespace Tests\Feature\MockApis;

use App\Models\ErpProduct;
use Database\Seeders\MockApiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ErpProductApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/mock/erp/products';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MockApiSeeder::class);
    }

    public function test_first_page_uses_default_page_size(): void
    {
        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 20)
            ->assertJsonPath('data.0.sku', 'ERP-0001')
            ->assertJsonPath('data.9.sku', 'ERP-0010')
            ->assertJsonStructure([
                'data' => [['id', 'sku', 'name', 'price', 'currency', 'stock_quantity', 'status', 'source_payload', 'updated_at', 'deleted_at']],
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['current_page', 'last_page', 'per_page', 'total', 'from', 'to'],
            ]);
    }

    public function test_pages_cover_every_product_exactly_once(): void
    {
        $skus = [];
        for ($page = 1; $page <= 3; $page++) {
            $response = $this->getJson(self::URL."?per_page=7&page={$page}")->assertOk();
            $skus = [...$skus, ...array_column($response->json('data'), 'sku')];
        }

        $this->assertCount(20, $skus);
        $this->assertSame($skus, array_unique($skus));
        $this->getJson(self::URL.'?per_page=7&page=3')->assertJsonCount(6, 'data')->assertJsonPath('links.next', null);
    }

    public function test_page_past_the_end_is_empty(): void
    {
        $this->getJson(self::URL.'?page=5')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 20);
    }

    public function test_next_link_keeps_query_string(): void
    {
        $next = $this->getJson(self::URL.'?per_page=5&status=active')->json('links.next');

        $this->assertStringContainsString('per_page=5', $next);
        $this->assertStringContainsString('status=active', $next);
        $this->assertStringContainsString('page=2', $next);
    }

    public function test_invalid_pagination_parameters_are_rejected(): void
    {
        $this->getJson(self::URL.'?per_page=0')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson(self::URL.'?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson(self::URL.'?page=0')->assertUnprocessable()->assertJsonValidationErrors('page');
        $this->getJson(self::URL.'?updated_since=yesterday-ish')->assertUnprocessable()->assertJsonValidationErrors('updated_since');
    }

    public function test_filter_by_status(): void
    {
        $this->getJson(self::URL.'?status=inactive')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.sku', 'ERP-0019');
    }

    public function test_filter_by_updated_since(): void
    {
        ErpProduct::query()->update(['updated_at' => Carbon::parse('2026-01-01 00:00:00')]);
        ErpProduct::where('sku', 'ERP-0004')->update(['updated_at' => Carbon::parse('2026-06-01 12:00:00')]);

        $this->getJson(self::URL.'?updated_since=2026-06-01T00:00:00Z')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.sku', 'ERP-0004');
    }

    public function test_show_by_sku(): void
    {
        $this->getJson(self::URL.'/ERP-0003')
            ->assertOk()
            ->assertJsonPath('data.sku', 'ERP-0003')
            ->assertJsonPath('data.name', 'Studio Monitor Pair')
            ->assertJsonPath('data.price', '349.00')
            ->assertJsonPath('data.source_payload.erp_item_no', 100003);

        $this->getJson(self::URL.'/NOPE')->assertNotFound();
    }

    public function test_create_product(): void
    {
        $this->postJson(self::URL, [
            'sku' => 'ERP-0100',
            'name' => 'Desk Lamp',
            'price' => 19.99,
            'stock_quantity' => 7,
            'source_payload' => ['erp_item_no' => 100100],
        ])
            ->assertCreated()
            ->assertJsonPath('data.sku', 'ERP-0100')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.price', '19.99');

        $this->assertDatabaseHas('erp_products', ['sku' => 'ERP-0100', 'stock_quantity' => 7]);
        $this->getJson(self::URL)->assertJsonPath('meta.total', 21);
    }

    public function test_create_validates_input(): void
    {
        $this->postJson(self::URL, [])->assertUnprocessable()->assertJsonValidationErrors(['sku', 'name', 'price']);
        $this->postJson(self::URL, ['sku' => 'ERP-0001', 'name' => 'X', 'price' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('sku');
        $this->postJson(self::URL, ['sku' => 'bad sku!', 'name' => 'X', 'price' => -1, 'status' => 'weird'])
            ->assertUnprocessable()->assertJsonValidationErrors(['sku', 'price', 'status']);
    }

    public function test_update_product_partially(): void
    {
        $before = ErpProduct::where('sku', 'ERP-0002')->first();
        $this->travel(5)->seconds();

        $this->patchJson(self::URL.'/ERP-0002', ['price' => 64.5, 'stock_quantity' => 3])
            ->assertOk()
            ->assertJsonPath('data.price', '64.50')
            ->assertJsonPath('data.stock_quantity', 3)
            ->assertJsonPath('data.name', 'Bluetooth Speaker');

        $this->assertTrue($before->fresh()->updated_at->gt($before->updated_at));
        $this->putJson(self::URL.'/ERP-0002', ['status' => 'inactive'])->assertOk()->assertJsonPath('data.status', 'inactive');
    }

    public function test_update_cannot_change_sku_and_requires_existing_product(): void
    {
        $this->patchJson(self::URL.'/ERP-0002', ['sku' => 'ERP-9999'])->assertUnprocessable()->assertJsonValidationErrors('sku');
        $this->patchJson(self::URL.'/NOPE', ['price' => 1])->assertNotFound();
    }

    public function test_remove_product_soft_deletes_it(): void
    {
        $this->deleteJson(self::URL.'/ERP-0020')->assertNoContent();

        $this->assertSoftDeleted('erp_products', ['sku' => 'ERP-0020']);
        $this->getJson(self::URL.'/ERP-0020')->assertNotFound();
        $this->getJson(self::URL)->assertJsonPath('meta.total', 19);

        $all = $this->getJson(self::URL.'?include_deleted=1&per_page=100')->assertJsonPath('meta.total', 20);
        $removed = collect($all->json('data'))->firstWhere('sku', 'ERP-0020');
        $this->assertNotNull($removed['deleted_at']);

        $this->deleteJson(self::URL.'/ERP-0020')->assertNotFound();
    }
}
