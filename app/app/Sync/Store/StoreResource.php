<?php

namespace App\Sync\Store;

/** Collections of the store API. The value is the URL path. */
enum StoreResource: string
{
    case Products = 'products';

    /** The field that identifies a record, in URLs and in the body of a create. */
    public function keyField(): string
    {
        return match ($this) {
            self::Products => 'sku',
        };
    }
}
