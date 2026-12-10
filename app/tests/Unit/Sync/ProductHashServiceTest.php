<?php

namespace Tests\Unit\Sync;

use App\Enums\ErpProductStatus;
use App\Sync\Hashing\HashConfig;
use App\Sync\Hashing\ProductHashService;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

class ProductHashServiceTest extends TestCase
{
    private ProductHashService $service;

    private HashConfig $config;

    protected function setUp(): void
    {
        $this->service = new ProductHashService;
        $this->config = HashConfig::fromArray([
            'include_fields' => ['name', 'price', 'stock_quantity', 'status', 'source_payload'],
            'ignore_fields' => ['source_payload.warehouse'],
        ]);
    }

    private function product(array $overrides = []): array
    {
        return array_replace([
            'id' => 1,
            'sku' => 'ERP-0001',
            'name' => 'Desk Lamp',
            'price' => '19.90',
            'stock_quantity' => 7,
            'status' => 'active',
            'updated_at' => '2026-12-10T10:00:00+00:00',
            'source_payload' => ['weight_kg' => 1.5, 'warehouse' => 'WH-EAST', 'tags' => ['a', 'b']],
        ], $overrides);
    }

    private function hash(array $product, ?HashConfig $config = null): string
    {
        return $this->service->hash($product, $config ?? $this->config);
    }

    public function test_canonical_form_is_pinned(): void
    {
        $config = HashConfig::fromArray([
            'include_fields' => ['stock_quantity', 'price', 'name', 'status', 'source_payload'],
            'ignore_fields' => ['source_payload.warehouse'],
        ]);
        $product = [
            'price' => '19.90',
            'name' => 'Lamp "Pro" / ü',
            'stock_quantity' => 7,
            'source_payload' => ['warehouse' => 'WH-1', 'weight_kg' => 1.50, 'b' => [3, 1], 'a' => null],
        ];

        $canonical = 'v1:{"fields":{"name":"Lamp \"Pro\" / ü","price":"19.90",'
            .'"source_payload":{"a":null,"b":[3,1],"weight_kg":1.5},"stock_quantity":7},"missing":["status"]}';

        $this->assertSame($canonical, $this->service->canonicalize($product, $config));
        $this->assertSame(hash('sha256', $canonical), $this->service->hash($product, $config));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->service->hash($product, $config));
    }

    public function test_hash_is_deterministic(): void
    {
        $this->assertSame($this->hash($this->product()), $this->hash($this->product()));
    }

    public function test_fields_that_are_not_included_do_not_affect_the_hash(): void
    {
        $this->assertSame(
            $this->hash($this->product()),
            $this->hash($this->product(['id' => 99, 'sku' => 'OTHER', 'updated_at' => 'later', 'brand_new_field' => 'x'])),
        );
    }

    public function test_ignored_nested_fields_do_not_affect_the_hash(): void
    {
        $moved = $this->product();
        $moved['source_payload']['warehouse'] = 'WH-WEST';
        $removed = $this->product();
        unset($removed['source_payload']['warehouse']);

        $this->assertSame($this->hash($this->product()), $this->hash($moved));
        $this->assertSame($this->hash($this->product()), $this->hash($removed));
    }

    public static function includedChanges(): array
    {
        return [
            'name' => [['name' => 'Desk Lamp XL']],
            'name case' => [['name' => 'desk lamp']],
            'name whitespace' => [['name' => 'Desk Lamp ']],
            'price' => [['price' => '19.91']],
            'stock' => [['stock_quantity' => 6]],
            'status' => [['status' => 'inactive']],
            'nested value' => [['source_payload' => ['weight_kg' => 1.6, 'warehouse' => 'WH-EAST', 'tags' => ['a', 'b']]]],
            'nested list order' => [['source_payload' => ['weight_kg' => 1.5, 'warehouse' => 'WH-EAST', 'tags' => ['b', 'a']]]],
            'nested key added' => [['source_payload' => ['weight_kg' => 1.5, 'warehouse' => 'WH-EAST', 'tags' => ['a', 'b'], 'color' => 'red']]],
        ];
    }

    #[DataProvider('includedChanges')]
    public function test_changes_to_included_fields_change_the_hash(array $overrides): void
    {
        $this->assertNotSame($this->hash($this->product()), $this->hash($this->product($overrides)));
    }

    public function test_key_order_does_not_matter(): void
    {
        $product = $this->product();
        $reordered = array_reverse($product, true);
        $reordered['source_payload'] = array_reverse($product['source_payload'], true);

        $this->assertSame($this->hash($product), $this->hash($reordered));
    }

    public function test_include_order_does_not_matter(): void
    {
        $reversed = HashConfig::fromArray([
            'include_fields' => ['source_payload', 'status', 'stock_quantity', 'price', 'name'],
            'ignore_fields' => ['source_payload.warehouse'],
        ]);

        $this->assertSame($this->hash($this->product()), $this->hash($this->product(), $reversed));
    }

    public function test_changing_the_configured_fields_changes_the_hash(): void
    {
        $fewer = HashConfig::fromArray(['include_fields' => ['name', 'price']]);

        $this->assertNotSame($this->hash($this->product()), $this->hash($this->product(), $fewer));
    }

    public function test_numbers_are_normalized(): void
    {
        $this->assertSame(
            $this->hash($this->product(['stock_quantity' => 7])),
            $this->hash($this->product(['stock_quantity' => 7.0])),
        );
        $this->assertSame(
            $this->hash($this->product(['price' => 19.9])),
            $this->hash($this->product(['price' => 19.90])),
        );
        $this->assertSame(
            $this->hash($this->product(['price' => -0.0])),
            $this->hash($this->product(['price' => 0])),
        );
    }

    public function test_strings_are_not_parsed_as_numbers(): void
    {
        // Strings are hashed exactly as given. A source that switches between
        // "19.90" and 19.9 produces a different hash: at worst an extra update,
        // never a missed one.
        $this->assertNotSame($this->hash($this->product(['price' => '19.90'])), $this->hash($this->product(['price' => '19.9'])));
        $this->assertNotSame($this->hash($this->product(['price' => '19.9'])), $this->hash($this->product(['price' => 19.9])));
        $this->assertNotSame($this->hash($this->product(['stock_quantity' => '7'])), $this->hash($this->product(['stock_quantity' => 7])));
    }

    public function test_missing_null_empty_and_false_are_all_different(): void
    {
        $missing = $this->product();
        unset($missing['status']);

        $hashes = [
            $this->hash($missing),
            $this->hash($this->product(['status' => null])),
            $this->hash($this->product(['status' => ''])),
            $this->hash($this->product(['status' => false])),
            $this->hash($this->product(['status' => 0])),
            $this->hash($this->product(['status' => []])),
        ];

        $this->assertCount(6, array_unique($hashes));
    }

    public function test_missing_fields_hash_consistently(): void
    {
        $a = ['name' => 'X'];
        $b = ['name' => 'X', 'unrelated' => 1];

        $this->assertSame($this->hash($a), $this->hash($b));
        $this->assertStringContainsString(
            '"missing":["price","source_payload","status","stock_quantity"]',
            $this->service->canonicalize($a, $this->config),
        );
    }

    public function test_booleans_differ_from_numbers_and_strings(): void
    {
        $this->assertCount(3, array_unique([
            $this->hash($this->product(['status' => true])),
            $this->hash($this->product(['status' => 1])),
            $this->hash($this->product(['status' => '1'])),
        ]));
    }

    public function test_enums_and_dates_are_normalized(): void
    {
        $this->assertSame(
            $this->hash($this->product(['status' => 'active'])),
            $this->hash($this->product(['status' => ErpProductStatus::Active])),
        );

        $config = HashConfig::fromArray(['include_fields' => ['at']]);
        $utc = new DateTimeImmutable('2026-12-10 10:00:00', new DateTimeZone('UTC'));
        $berlin = new DateTimeImmutable('2026-12-10 11:00:00', new DateTimeZone('Europe/Berlin'));

        $this->assertSame($this->hash(['at' => $utc], $config), $this->hash(['at' => $berlin], $config));
        $this->assertSame(
            'v1:{"fields":{"at":"2026-12-10T10:00:00.000000+00:00"},"missing":[]}',
            $this->service->canonicalize(['at' => $berlin], $config),
        );
    }

    public static function unhashableValues(): array
    {
        return [
            'NAN' => [NAN], 'INF' => [INF], 'object' => [new stdClass], 'closure' => [fn () => 1],
            'invalid utf-8' => ["\xB1\x31"], 'nested object' => [['x' => new stdClass]],
        ];
    }

    #[DataProvider('unhashableValues')]
    public function test_unhashable_values_throw(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->hash($this->product(['name' => $value]));
    }

    public function test_a_closure_in_the_product_is_never_called(): void
    {
        $called = false;
        try {
            $this->hash($this->product(['name' => function () use (&$called) {
                $called = true;
            }]));
        } catch (InvalidArgumentException) {
        }

        $this->assertFalse($called);
    }
}
