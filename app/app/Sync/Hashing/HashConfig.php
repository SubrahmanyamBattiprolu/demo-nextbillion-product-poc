<?php

namespace App\Sync\Hashing;

use App\Sync\Exceptions\InvalidSyncConfiguration;
use App\Sync\Support\FieldPath;

/**
 * Which product fields go into the source hash.
 *
 *   {"include_fields": ["name", "price", "source_payload"],
 *    "ignore_fields":  ["source_payload.warehouse"]}
 *
 * Rules (violations throw InvalidSyncConfiguration, listing all of them):
 *  - include_fields: required, 1..100 unique field paths; no entry may lie
 *    inside another ("source_payload" and "source_payload.x" together is invalid).
 *  - ignore_fields: optional, 0..100 unique field paths, each strictly inside
 *    an included field. Use it to drop nested keys of an included object.
 *  - No other keys are allowed.
 * Order of entries does not matter; both lists are sorted.
 */
final class HashConfig
{
    public const MAX_FIELDS = 100;

    /**
     * @param  list<string>  $includeFields
     * @param  list<string>  $ignoreFields
     */
    private function __construct(
        public readonly array $includeFields,
        public readonly array $ignoreFields,
    ) {}

    public static function fromArray(mixed $config): self
    {
        $errors = [];

        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            throw new InvalidSyncConfiguration(['hash: must be an object with include_fields']);
        }

        foreach (array_diff(array_keys($config), ['include_fields', 'ignore_fields']) as $key) {
            $errors[] = "hash.{$key}: unknown key";
        }

        $include = self::paths($config, 'include_fields', required: true, errors: $errors);
        $ignore = self::paths($config, 'ignore_fields', required: false, errors: $errors);

        foreach ($include as $a) {
            foreach ($include as $b) {
                if (FieldPath::isAncestorOf($a, $b)) {
                    $errors[] = "hash.include_fields: \"{$b}\" is already covered by \"{$a}\"";
                }
            }
        }

        foreach ($ignore as $path) {
            if (in_array($path, $include, true)) {
                $errors[] = "hash.ignore_fields: \"{$path}\" is also in include_fields; remove it from include_fields instead";
            } elseif (! self::isInsideAny($path, $include)) {
                $errors[] = "hash.ignore_fields: \"{$path}\" is not inside any included field";
            }
        }

        if ($errors !== []) {
            throw new InvalidSyncConfiguration($errors);
        }

        sort($include, SORT_STRING);
        sort($ignore, SORT_STRING);

        return new self($include, $ignore);
    }

    /**
     * Ignored paths inside $includedField, relative to it, as key segments.
     *
     * @return list<list<string>>
     */
    public function ignoredInside(string $includedField): array
    {
        $relative = [];
        foreach ($this->ignoreFields as $path) {
            if (FieldPath::isAncestorOf($includedField, $path)) {
                $relative[] = explode('.', substr($path, strlen($includedField) + 1));
            }
        }

        return $relative;
    }

    /** @return list<string> */
    private static function paths(array $config, string $key, bool $required, array &$errors): array
    {
        if (! array_key_exists($key, $config)) {
            if ($required) {
                $errors[] = "hash.{$key}: is required";
            }

            return [];
        }

        $value = $config[$key];
        if (! is_array($value) || ! array_is_list($value)) {
            $errors[] = "hash.{$key}: must be a list of field paths";

            return [];
        }
        if ($required && $value === []) {
            $errors[] = "hash.{$key}: must name at least one field";
        }
        if (count($value) > self::MAX_FIELDS) {
            $errors[] = "hash.{$key}: at most ".self::MAX_FIELDS.' entries are allowed';
        }

        $paths = [];
        foreach ($value as $i => $path) {
            if (! FieldPath::isValid($path)) {
                $errors[] = "hash.{$key}.{$i}: ".self::describe($path).' is not a valid field path (letters, digits and _, separated by dots)';
            } elseif (in_array($path, $paths, true)) {
                $errors[] = "hash.{$key}.{$i}: \"{$path}\" is listed twice";
            } else {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /** @param list<string> $include */
    private static function isInsideAny(string $path, array $include): bool
    {
        foreach ($include as $field) {
            if (FieldPath::isAncestorOf($field, $path)) {
                return true;
            }
        }

        return false;
    }

    private static function describe(mixed $value): string
    {
        return is_string($value) ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : get_debug_type($value);
    }
}
