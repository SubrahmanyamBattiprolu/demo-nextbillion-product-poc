<?php

namespace App\Sync\Filtering;

/**
 * {"match": "all" | "any", "rules": [<condition>, ...]}
 * "match" defaults to "all"; "rules" is required (it may be empty, see FilterConfig).
 */
final class RuleGroup
{
    public const MAX_RULES = 50;

    /** @param list<Condition> $rules */
    private function __construct(
        public readonly MatchMode $match,
        public readonly array $rules,
    ) {}

    /** @param list<string> $errors */
    public static function fromArray(mixed $group, string $at, array &$errors): ?self
    {
        $before = count($errors);

        if (! is_array($group) || ($group !== [] && array_is_list($group))) {
            $errors[] = "{$at}: must be an object with match and rules";

            return null;
        }

        foreach (array_diff(array_keys($group), ['match', 'rules']) as $key) {
            $errors[] = "{$at}.{$key}: unknown key";
        }

        $match = MatchMode::All;
        if (array_key_exists('match', $group)) {
            $match = is_string($group['match']) ? MatchMode::tryFrom($group['match']) : null;
            if ($match === null) {
                $errors[] = "{$at}.match: must be \"all\" or \"any\"";
            }
        }

        $rules = [];
        if (! array_key_exists('rules', $group)) {
            $errors[] = "{$at}.rules: is required";
        } elseif (! is_array($group['rules']) || ! array_is_list($group['rules'])) {
            $errors[] = "{$at}.rules: must be a list";
        } elseif (count($group['rules']) > self::MAX_RULES) {
            $errors[] = "{$at}.rules: at most ".self::MAX_RULES.' rules are allowed';
        } else {
            foreach ($group['rules'] as $i => $rule) {
                $condition = Condition::fromArray($rule, "{$at}.rules.{$i}", $errors);
                if ($condition !== null) {
                    $rules[] = $condition;
                }
            }
        }

        return count($errors) === $before ? new self($match, $rules) : null;
    }

    public function isEmpty(): bool
    {
        return $this->rules === [];
    }
}
