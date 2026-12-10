<?php

namespace App\Sync\Clients;

use App\Sync\Exceptions\ErpScanException;
use App\Sync\ProductObservationRecorder;
use Illuminate\Support\Carbon;

/**
 * One validated page of the ERP change feed (/products/changes). Fails with
 * ErpScanException unless every product is well-formed, carries updated_at,
 * and the page is strictly ordered by (updated_at, id) after the cursor it was
 * requested with, ending at meta.next_cursor.
 */
final class ErpChangePage
{
    /**
     * @param  list<array<string, mixed>>  $present  products that exist in the ERP
     * @param  array<string, Carbon>  $deleted  sku => deleted_at
     */
    private function __construct(
        public readonly int $page,
        public readonly array $present,
        public readonly array $deleted,
        public readonly bool $hasMore,
        public readonly ?ErpCursor $next,
    ) {}

    public static function fromResponse(int $page, ?ErpCursor $after, mixed $json): self
    {
        $fail = fn (string $reason) => throw ErpScanException::page($page, $reason);

        if (! is_array($json) || ! isset($json['data'], $json['meta']) || ! is_array($json['data'])
            || ! array_is_list($json['data']) || ! is_array($json['meta'])) {
            $fail('response has no data list/meta');
        }
        if (! is_bool($json['meta']['has_more'] ?? null)) {
            $fail('meta.has_more is missing');
        }
        if ($json['meta']['has_more'] && $json['data'] === []) {
            $fail('meta.has_more is true on an empty page');
        }

        $present = [];
        $deleted = [];
        $previous = $after;
        foreach ($json['data'] as $i => $product) {
            if (($error = ErpPage::productError($product, allowDeleted: true)) !== null) {
                $fail("product {$i}: {$error}");
            }
            $updatedAt = ProductObservationRecorder::timestamp($product['updated_at'] ?? null);
            if ($updatedAt === null) {
                $fail("product {$product['sku']}: updated_at is missing");
            }
            $position = new ErpCursor($updatedAt, $product['id']);
            if ($previous !== null && ! $position->after($previous)) {
                $fail("product {$product['sku']} is out of (updated_at, id) order");
            }
            $previous = $position;

            if (($product['deleted_at'] ?? null) !== null) {
                $deletedAt = ProductObservationRecorder::timestamp($product['deleted_at']) ?? $fail("product {$product['sku']}: deleted_at is invalid");
                unset($present[$product['sku']]);
                $deleted[$product['sku']] = $deletedAt;
            } else {
                unset($deleted[$product['sku']]);
                $present[$product['sku']] = $product;
            }
        }

        $next = null;
        if ($json['data'] !== []) {
            $nc = $json['meta']['next_cursor'] ?? null;
            $next = is_array($nc) ? ErpCursor::fromArray($nc) : null;
            if ($next === null || ! $next->equals($previous)) {
                $fail('meta.next_cursor does not match the last product');
            }
        }

        return new self($page, array_values($present), $deleted, $json['meta']['has_more'], $next);
    }
}
