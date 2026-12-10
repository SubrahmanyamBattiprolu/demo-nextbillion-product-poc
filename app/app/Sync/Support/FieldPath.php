<?php

namespace App\Sync\Support;

/**
 * Dot-separated paths into product arrays, e.g. "price" or "source_payload.weight_kg".
 *
 * Paths are plain keys only: no wildcards ("*"), no "{first}"/"{last}"
 * placeholders and no expressions, unlike Laravel's data_get(). A path is
 * never evaluated as code.
 */
final class FieldPath
{
    public const MAX_LENGTH = 255;

    public const MAX_DEPTH = 10;

    private const PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z0-9_]+)*$/';

    public static function isValid(mixed $path): bool
    {
        return is_string($path)
            && strlen($path) <= self::MAX_LENGTH
            && preg_match(self::PATTERN, $path) === 1
            && substr_count($path, '.') < self::MAX_DEPTH;
    }

    /**
     * @return array{0: bool, 1: mixed} [found, value]. A key that exists with a
     *                                  null value is found; a key that does not exist, or a path that
     *                                  runs through a non-array, is not found.
     */
    public static function get(array $data, string $path): array
    {
        $current = $data;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return [false, null];
            }
            $current = $current[$segment];
        }

        return [true, $current];
    }

    /** True when $descendant lies strictly below $ancestor ("a" is an ancestor of "a.b"). */
    public static function isAncestorOf(string $ancestor, string $descendant): bool
    {
        return str_starts_with($descendant, $ancestor.'.');
    }

    /**
     * Remove the value at $segments (relative to $data). Missing keys are ignored.
     *
     * @param  list<string>  $segments
     */
    public static function forget(array $data, array $segments): array
    {
        $key = array_shift($segments);

        if (! array_key_exists($key, $data)) {
            return $data;
        }

        if ($segments === []) {
            unset($data[$key]);
        } elseif (is_array($data[$key])) {
            $data[$key] = self::forget($data[$key], $segments);
        }

        return $data;
    }
}
