<?php

namespace Tests\Feature\Sync\Fakes;

use App\Sync\Erp\ErpRecordRules;

/** Rules for a resource that is not a product. */
final class OrderRules implements ErpRecordRules
{
    public function name(): string
    {
        return 'order';
    }

    public function keyField(): string
    {
        return 'number';
    }

    public function error(mixed $record, bool $allowDeleted = false): ?string
    {
        return is_string($record['number'] ?? null) ? null : 'number is missing';
    }
}
