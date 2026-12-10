<?php

namespace App\Sync\Filtering;

final class ConditionOutcome
{
    public function __construct(
        public readonly Condition $condition,
        public readonly bool $passed,
        public readonly ConditionReason $reason,
    ) {}

    public function toArray(): array
    {
        return ['rule' => $this->condition->describeRule(), 'passed' => $this->passed, 'reason' => $this->reason->value];
    }
}
