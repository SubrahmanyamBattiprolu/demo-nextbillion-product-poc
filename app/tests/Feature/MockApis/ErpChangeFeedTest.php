<?php

namespace Tests\Feature\MockApis;

use App\Models\ErpProduct;
use Database\Seeders\MockApiSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ErpChangeFeedTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/mock/erp/products/changes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->seed(MockApiSeeder::class);
    }

    public function test_the_feed_pages_by_updated_at_then_id_and_includes_deletions(): void
    {
        $this->travel(1)->minutes();
        ErpProduct::where('sku', 'ERP-0001')->sole()->update(['price' => '1.00']);
        $this->travel(1)->minutes();
        ErpProduct::where('sku', 'ERP-0002')->sole()->delete();

        $seen = [];
        $query = ['limit' => 7];
        do {
            $json = $this->getJson(self::URL.'?'.http_build_query($query))->assertOk()->json();
            $seen = [...$seen, ...array_column($json['data'], 'sku')];
            $this->assertLessThanOrEqual(7, count($json['data']));
            $query = ['limit' => 7, 'updated_after' => $json['meta']['next_cursor']['updated_at'] ?? null, 'after_id' => $json['meta']['next_cursor']['id'] ?? 0];
        } while ($json['meta']['has_more']);

        $this->assertCount(20, $seen);
        $this->assertSame(['ERP-0001', 'ERP-0002'], array_slice($seen, -2), 'most recently changed last');
        $this->assertCount(20, array_unique($seen), 'no product twice');
        $deleted = collect($this->getJson(self::URL.'?limit=100')->json('data'))->firstWhere('sku', 'ERP-0002');
        $this->assertNotNull($deleted['deleted_at']);
    }

    public function test_the_cursor_excludes_what_was_already_read(): void
    {
        $this->travel(1)->minutes();
        $changed = ErpProduct::where('sku', 'ERP-0005')->sole();
        $changed->update(['stock_quantity' => 1]);

        $json = $this->getJson(self::URL.'?'.http_build_query(['updated_after' => now()->subSeconds(30)->toIso8601String()]))->assertOk()->json();
        $this->assertSame(['ERP-0005'], array_column($json['data'], 'sku'));
        $this->assertFalse($json['meta']['has_more']);
        $this->assertSame(['updated_at' => now()->toIso8601String(), 'id' => $changed->id], $json['meta']['next_cursor']);

        $after = $this->getJson(self::URL.'?'.http_build_query(['updated_after' => now()->toIso8601String(), 'after_id' => $changed->id]))->json();
        $this->assertSame([], $after['data']);
        $this->assertNull($after['meta']['next_cursor']);
    }

    public function test_changes_is_not_taken_for_a_sku_and_show_can_include_deleted(): void
    {
        $this->getJson('/api/mock/erp/products/changes?limit=0')->assertStatus(422);

        ErpProduct::where('sku', 'ERP-0003')->sole()->delete();
        $this->getJson('/api/mock/erp/products/ERP-0003')->assertNotFound();
        $this->getJson('/api/mock/erp/products/ERP-0003?include_deleted=1')->assertOk()->assertJsonPath('data.sku', 'ERP-0003')
            ->assertJsonPath('data.deleted_at', now()->toIso8601String());
    }
}
