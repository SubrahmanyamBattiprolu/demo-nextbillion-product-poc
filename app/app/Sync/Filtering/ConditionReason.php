<?php

namespace App\Sync\Filtering;

enum ConditionReason: string
{
    case Matched = 'matched';
    case NotMatched = 'not_matched';
    /** The field path does not exist in the product. Always fails. */
    case MissingField = 'missing_field';
    /** The product value cannot be compared with this operator (e.g. "abc" > 5). Always fails. */
    case TypeMismatch = 'type_mismatch';
}
