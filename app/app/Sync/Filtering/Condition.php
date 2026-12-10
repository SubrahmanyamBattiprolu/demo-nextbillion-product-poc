<?php

namespace App\Sync\Filtering;

use App\Sync\Support\FieldPath;

/**
 * One validated rule: {"field": "<path>", "operator": "<operator>", "value": <value>}.
 *
 * Value types by operator:
 *  - equals, not_equals: string, int, float, bool or null
 *  - >, >=, <, <=:       int or float (a JSON number; strings and bools are rejected)
 *  - in, not_in:         a non-empty list (max 1000) of string, int, float, bool or null
 */
final class Condition
{
    public const MAX_LIST_ITEMS = 1000;

    private function __construct(
        public readonly string $field,
        public readonly Operator $operator,
        public readonly mixed $value,
    ) {}

    /** @param list<string> $errors collects validation errors; returns null when invalid */
    public static function fromArray(mixed $rule, string $at, array &$errors): ?self
    {
        $before = count($errors);

        if (! is_array($rule) || ($rule !== [] && array_is_list($rule))) {
            $errors[] = "{$at}: must be an object with field, operator and value";

            return null;
        }

        foreach (array_diff(array_keys($rule), ['field', 'operator', 'value']) as $key) {
            $errors[] = "{$at}.{$key}: unknown key";
        }
        foreach (['field', 'operator', 'value'] as $key) {
            if (! array_key_exists($key, $rule)) {
                $errors[] = "{$at}.{$key}: is required";
            }
        }

        $field = $rule['field'] ?? null;
        if (array_key_exists('field', $rule) && ! FieldPath::isValid($field)) {
            $errors[] = "{$at}.field: ".self::describe($field).' is not a valid field path (letters, digits and _, separated by dots)';
        }

        $operator = is_string($rule['operator'] ?? null) ? Operator::tryFrom($rule['operator']) : null;
        if (array_key_exists('operator', $rule) && $operator === null) {
            $errors[] = "{$at}.operator: unsupported operator ".self::describe($rule['operator'] ?? null)
                .'; allowed: '.implode(', ', Operator::values());
        }

        if ($operator !== null && array_key_exists('value', $rule)) {
            $error = self::valueError($operator, $rule['value']);
            if ($error !== null) {
                $errors[] = "{$at}.value: {$error}";
            }
        }

        return count($errors) === $before ? new self($field, $operator, $rule['value']) : null;
    }

    public function describeRule(): string
    {
        return $this->field.' '.$this->operator->value.' '
            .json_encode($this->value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function valueError(Operator $operator, mixed $value): ?string
    {
        if ($operator->isOrdering()) {
            return self::isNumber($value) ? null
                : "operator \"{$operator->value}\" needs a number, got ".self::describe($value);
        }

        if ($operator->takesList()) {
            if (! is_array($value) || ! array_is_list($value) || $value === []) {
                return "operator \"{$operator->value}\" needs a non-empty list, got ".self::describe($value);
            }
            if (count($value) > self::MAX_LIST_ITEMS) {
                return 'at most '.self::MAX_LIST_ITEMS.' list items are allowed';
            }
            foreach ($value as $i => $item) {
                if (! self::isScalarOrNull($item)) {
                    return "item {$i} must be a string, number, boolean or null, got ".self::describe($item);
                }
            }

            return null;
        }

        return self::isScalarOrNull($value) ? null
            : "operator \"{$operator->value}\" needs a string, number, boolean or null, got ".self::describe($value);
    }

    private static function isNumber(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }

    private static function isScalarOrNull(mixed $value): bool
    {
        return $value === null || is_string($value) || is_bool($value) || self::isNumber($value);
    }

    private static function describe(mixed $value): string
    {
        return is_string($value)
            ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
            : get_debug_type($value);
    }
}
