<?php

namespace App\Sync\Clients;

use App\Sync\Exceptions\ErpScanException;
use App\Sync\Support\DecimalNumber;

/**
 * One validated page of the mock ERP product list. Construction fails with
 * ErpScanException unless the page is complete and well-formed.
 */
final class ErpPage
{
    private const SKU_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    /** @param list<array<string, mixed>> $products */
    private function __construct(
        public readonly int $page,
        public readonly int $lastPage,
        public readonly int $total,
        public readonly array $products,
    ) {}

    public static function fromResponse(int $page, int $perPage, mixed $json): self
    {
        $fail = fn (string $reason) => throw ErpScanException::page($page, $reason);

        if (! is_array($json) || ! isset($json['data'], $json['meta']) || ! is_array($json['meta'])) {
            $fail('response has no data/meta');
        }
        if (! is_array($json['data']) || ! array_is_list($json['data'])) {
            $fail('data is not a list');
        }

        $meta = $json['meta'];
        foreach (['current_page', 'last_page', 'per_page', 'total'] as $key) {
            if (! is_int($meta[$key] ?? null) || $meta[$key] < 0) {
                $fail("meta.{$key} is missing or not a non-negative integer");
            }
        }
        if ($meta['current_page'] !== $page) {
            $fail("meta.current_page is {$meta['current_page']}, expected {$page}");
        }
        if ($meta['per_page'] !== $perPage) {
            $fail("meta.per_page is {$meta['per_page']}, expected {$perPage}");
        }
        if ($meta['last_page'] < 1 || $page > $meta['last_page']) {
            $fail("page is beyond meta.last_page {$meta['last_page']}");
        }

        $expectedCount = $page < $meta['last_page']
            ? $perPage
            : $meta['total'] - ($page - 1) * $perPage;
        if ($expectedCount < 0 || count($json['data']) !== $expectedCount) {
            $fail('contains '.count($json['data'])." products, expected {$expectedCount}");
        }

        $skus = [];
        foreach ($json['data'] as $i => $product) {
            $error = self::productError($product);
            if ($error !== null) {
                $fail("product {$i}: {$error}");
            }
            if (isset($skus[$product['sku']])) {
                $fail("SKU {$product['sku']} appears twice");
            }
            $skus[$product['sku']] = true;
        }

        return new self($page, $meta['last_page'], $meta['total'], $json['data']);
    }

    public static function productError(mixed $product, bool $allowDeleted = false): ?string
    {
        if (! is_array($product) || array_is_list($product)) {
            return 'is not an object';
        }
        if (! is_int($product['id'] ?? null) || $product['id'] < 1) {
            return 'id is missing or invalid';
        }
        if (! is_string($product['sku'] ?? null) || preg_match(self::SKU_PATTERN, $product['sku']) !== 1) {
            return 'sku is missing or invalid';
        }
        if (! is_string($product['name'] ?? null) || $product['name'] === '') {
            return 'name is missing';
        }
        if (DecimalNumber::canonical($product['price'] ?? null) === null) {
            return 'price is missing or not a decimal';
        }
        if (! is_int($product['stock_quantity'] ?? null) || $product['stock_quantity'] < 0) {
            return 'stock_quantity is missing or invalid';
        }
        if (! is_string($product['status'] ?? null)) {
            return 'status is missing';
        }
        if (! $allowDeleted && ($product['deleted_at'] ?? null) !== null) {
            return 'is a deleted product';
        }

        return null;
    }
}
