<?php

namespace App\Sync\Filtering;

use App\Sync\Exceptions\InvalidSyncConfiguration;

/**
 * {
 *   "create_policy": <rule group>,  // products not yet in the store
 *   "update_filter": <rule group>,  // changed products already in the store
 *   "bypass_filter": <rule group>   // changed products that skip update_filter
 * }
 *
 * Every key is optional. Absent or empty groups mean:
 *  - create_policy: every new product may be created
 *  - update_filter: every changed product may be updated
 *  - bypass_filter: nothing bypasses update_filter
 * Unknown keys and invalid groups throw InvalidSyncConfiguration listing all errors.
 */
final class FilterConfig
{
    private const KEYS = ['create_policy', 'update_filter', 'bypass_filter'];

    private function __construct(
        public readonly ?RuleGroup $createPolicy,
        public readonly ?RuleGroup $updateFilter,
        public readonly ?RuleGroup $bypassFilter,
    ) {}

    public static function fromArray(mixed $config): self
    {
        if ($config === null) {
            return new self(null, null, null);
        }

        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            throw new InvalidSyncConfiguration(['filters: must be an object']);
        }

        $errors = [];
        foreach (array_diff(array_keys($config), self::KEYS) as $key) {
            $errors[] = "filters.{$key}: unknown key; allowed: ".implode(', ', self::KEYS);
        }

        $groups = [];
        foreach (self::KEYS as $key) {
            $groups[$key] = ($config[$key] ?? null) === null
                ? null
                : RuleGroup::fromArray($config[$key], "filters.{$key}", $errors);
        }

        if ($errors !== []) {
            throw new InvalidSyncConfiguration($errors);
        }

        return new self($groups['create_policy'], $groups['update_filter'], $groups['bypass_filter']);
    }
}
