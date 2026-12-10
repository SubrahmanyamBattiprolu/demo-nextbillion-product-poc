<?php

namespace App\Sync\Hashing;

use App\Sync\Support\DecimalNumber;
use App\Sync\Support\FieldPath;
use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

/**
 * SHA-256 of the configured product fields, after deterministic normalization.
 *
 * Canonical form (hashed as UTF-8): "v1:" followed by
 *   {"fields":{<path>:<value>,...},"missing":[<path>,...]}
 * where
 *  - only include_fields are read; ignore_fields are removed from inside them;
 *  - "fields" holds every included path that exists in the product (a null value
 *    exists); "missing" lists the included paths that do not. Missing and null
 *    therefore hash differently, and adding or removing a key is a change;
 *  - object keys are sorted by byte order at every level; list order is kept;
 *  - ints and floats are written as canonical decimals, so 5, 5.0 and 5.00
 *    are equal; strings are kept exactly as given (no trimming, no case
 *    folding, no numeric parsing), so the string "5" differs from the number 5;
 *  - booleans and null are JSON literals; strings are JSON strings with
 *    unescaped Unicode and slashes;
 *  - BackedEnum → its value; DateTimeInterface → UTC "Y-m-d\TH:i:s.uP";
 *  - anything else (other objects, resources, NAN, INF, invalid UTF-8)
 *    throws InvalidArgumentException rather than producing an unstable hash.
 *
 * The algorithm version ("v1") is part of the hashed text, so a future change
 * to the rules changes every hash instead of silently mixing schemes.
 */
final class ProductHashService
{
    public const VERSION = 'v1';

    public function hash(array $product, HashConfig $config): string
    {
        return hash('sha256', $this->canonicalize($product, $config));
    }

    public function canonicalize(array $product, HashConfig $config): string
    {
        $fields = [];
        $missing = [];

        foreach ($config->includeFields as $path) {
            [$found, $value] = FieldPath::get($product, $path);

            if (! $found) {
                $missing[] = $path;

                continue;
            }

            if (is_array($value)) {
                foreach ($config->ignoredInside($path) as $segments) {
                    $value = FieldPath::forget($value, $segments);
                }
            }

            $fields[$path] = $value;
        }

        return self::VERSION.':{"fields":'.$this->encodeObject($fields, 'fields')
            .',"missing":'.$this->encodeList($missing, 'missing').'}';
    }

    private function encode(mixed $value, string $at): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => DecimalNumber::canonical($value)
                ?? throw new InvalidArgumentException("Cannot hash non-finite number at {$at}"),
            is_string($value) => $this->encodeString($value, $at),
            is_array($value) => array_is_list($value) ? $this->encodeList($value, $at) : $this->encodeObject($value, $at),
            $value instanceof BackedEnum => $this->encode($value->value, $at),
            $value instanceof DateTimeInterface => $this->encodeString(
                DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
                $at,
            ),
            default => throw new InvalidArgumentException('Cannot hash value of type '.get_debug_type($value)." at {$at}"),
        };
    }

    private function encodeList(array $list, string $at): string
    {
        $parts = [];
        foreach ($list as $i => $item) {
            $parts[] = $this->encode($item, "{$at}.{$i}");
        }

        return '['.implode(',', $parts).']';
    }

    private function encodeObject(array $object, string $at): string
    {
        if ($object === []) {
            return '{}';
        }

        uksort($object, fn ($a, $b) => strcmp((string) $a, (string) $b));

        $parts = [];
        foreach ($object as $key => $item) {
            $parts[] = $this->encodeString((string) $key, $at).':'.$this->encode($item, "{$at}.{$key}");
        }

        return '{'.implode(',', $parts).'}';
    }

    private function encodeString(string $value, string $at): string
    {
        try {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException("Cannot hash invalid UTF-8 string at {$at}");
        }
    }
}
