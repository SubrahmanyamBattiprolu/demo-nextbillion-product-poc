<?php

namespace App\Sync\Support;

use Illuminate\Support\Carbon;
use Throwable;

/** Parses ERP timestamps to UTC. */
final class ErpTimestamp
{
    /** Null when the value is missing or not a date. */
    public static function parse(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
