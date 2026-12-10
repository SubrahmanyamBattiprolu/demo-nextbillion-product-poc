<?php

namespace App\Sync\Filtering;

final class RuleGroupResult
{
    /** @param list<ConditionOutcome> $outcomes every rule, in configured order */
    public function __construct(
        public readonly bool $passed,
        public readonly MatchMode $match,
        public readonly array $outcomes,
    ) {}

    /** @return list<ConditionOutcome> */
    public function failed(): array
    {
        return array_values(array_filter($this->outcomes, fn (ConditionOutcome $o) => ! $o->passed));
    }

    public function toArray(): array
    {
        return [
            'passed' => $this->passed,
            'match' => $this->match->value,
            'rules' => array_map(fn (ConditionOutcome $o) => $o->toArray(), $this->outcomes),
        ];
    }
}
