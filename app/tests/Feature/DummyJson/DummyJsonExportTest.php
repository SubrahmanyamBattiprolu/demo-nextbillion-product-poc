<?php

namespace Tests\Feature\DummyJson;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class DummyJsonExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Sleep::fake();
        Http::preventStrayRequests();
        config(['services.dummyjson.page_size' => 2]);
    }

    /** Serves $total items named "{resource} {n}", honouring limit and skip. */
    private function fakeCollection(string $resource, int $total): void
    {
        Http::fake(["dummyjson.com/{$resource}*" => function (Request $request) use ($resource, $total) {
            ['limit' => $limit, 'skip' => $skip] = $request->data();
            $ids = $skip < $total ? range($skip + 1, min($skip + $limit, $total)) : [];

            return Http::response([
                $resource => array_map(fn (int $id) => ['id' => $id, 'title' => "{$resource} {$id}"], $ids),
                'total' => $total,
                'skip' => (int) $skip,
                'limit' => count($ids),
            ]);
        }]);
    }

    public function test_it_saves_every_page_as_one_json_array(): void
    {
        $this->fakeCollection('products', 5);

        $this->getJson('/products')
            ->assertOk()
            ->assertExactJson(['resource' => 'products', 'count' => 5, 'disk' => 'public', 'path' => 'products.json']);

        $saved = json_decode(Storage::disk('public')->get('products.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([1, 2, 3, 4, 5], array_column($saved, 'id'));
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => $r->data() == ['limit' => 2, 'skip' => 4]);
    }

    public function test_an_empty_collection_saves_an_empty_array(): void
    {
        $this->fakeCollection('products', 0);

        $this->getJson('/products')->assertOk()->assertJsonPath('count', 0);

        $this->assertSame('[]', Storage::disk('public')->get('products.json'));
    }

    public function test_the_orders_route_exports_the_orders_collection(): void
    {
        $this->fakeCollection('orders', 3);

        $this->getJson('/orders')->assertOk()->assertJsonPath('count', 3);

        $this->assertCount(3, json_decode(Storage::disk('public')->get('orders.json'), true));
    }

    public function test_a_failed_download_keeps_the_previous_file(): void
    {
        Storage::disk('public')->put('products.json', '[{"id":99}]');
        Http::fake(['dummyjson.com/*' => Http::sequence()
            ->push(['products' => [['id' => 1], ['id' => 2]], 'total' => 4])
            ->push('Not found', 404)]);

        $this->getJson('/products')->assertStatus(500);

        $this->assertSame('[{"id":99}]', Storage::disk('public')->get('products.json'));
    }
}
