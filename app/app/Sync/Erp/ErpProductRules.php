<?php

namespace App\Sync\Erp;

use App\Sync\Support\DecimalNumber;

/** Rules for ERP products, see ErpProductSource for the format. */
final class ErpProductRules implements ErpRecordRules
{
    private const SKU_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/';

    public function name(): string
    {
        return 'product';
    }

    public function keyField(): string
    {
        return 'sku';
    }

    public function error(mixed $record, bool $allowDeleted = false): ?string
    {
        if (! is_array($record) || array_is_list($record)) {
            return 'is not an object';
        }
        if (! is_int($record['id'] ?? null) || $record['id'] < 1) {
            return 'id is missing or invalid';
        }
        if (! is_string($record['sku'] ?? null) || preg_match(self::SKU_PATTERN, $record['sku']) !== 1) {
            return 'sku is missing or invalid';
        }
        if (! is_string($record['name'] ?? null) || $record['name'] === '') {
            return 'name is missing';
        }
        if (DecimalNumber::canonical($record['price'] ?? null) === null) {
            return 'price is missing or not a decimal';
        }
        if (! is_int($record['stock_quantity'] ?? null) || $record['stock_quantity'] < 0) {
            return 'stock_quantity is missing or invalid';
        }
        if (! is_string($record['status'] ?? null)) {
            return 'status is missing';
        }
        if (! $allowDeleted && ($record['deleted_at'] ?? null) !== null) {
            return 'is a deleted product';
        }

        return null;
    }
}
