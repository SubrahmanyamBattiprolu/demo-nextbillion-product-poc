<?php

namespace App\Sync\Filtering;

/**
 * The only comparison operators a filter rule may use. Each maps to fixed
 * comparison code in ProductFilterService; nothing from configuration is ever
 * executed or used as a function or method name.
 */
enum Operator: string
{
    case Equals = 'equals';
    case NotEquals = 'not_equals';
    case GreaterThan = '>';
    case GreaterThanOrEqual = '>=';
    case LessThan = '<';
    case LessThanOrEqual = '<=';
    case In = 'in';
    case NotIn = 'not_in';

    public function isOrdering(): bool
    {
        return in_array($this, [self::GreaterThan, self::GreaterThanOrEqual, self::LessThan, self::LessThanOrEqual], true);
    }

    public function takesList(): bool
    {
        return $this === self::In || $this === self::NotIn;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $op) => $op->value, self::cases());
    }
}
