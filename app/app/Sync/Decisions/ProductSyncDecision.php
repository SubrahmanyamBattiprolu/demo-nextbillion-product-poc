<?php

namespace App\Sync\Decisions;

use App\Sync\Filtering\RuleGroupResult;

/**
 * The outcome of ProductFilterService::decide(). A decision never marks a
 * product as synchronized; only a successful push followed by
 * ProductSyncState::markSynced() does.
 */
final class ProductSyncDecision
{
    public function __construct(
        public readonly SyncDecision $decision,
        public readonly string $reason,
        public readonly string $sourceHash,
        public readonly ?string $syncedHash,
        public readonly bool $bypassed = false,
        /** Result of the rule group that determined the decision, if one was evaluated. */
        public readonly ?RuleGroupResult $evaluation = null,
    ) {}

    /** The source differs from what was last pushed successfully. */
    public function hasPendingChanges(): bool
    {
        return $this->sourceHash !== $this->syncedHash;
    }

    public function toArray(): array
    {
        return [
            'decision' => $this->decision->value,
            'reason' => $this->reason,
            'bypassed' => $this->bypassed,
            'source_hash' => $this->sourceHash,
            'synced_hash' => $this->syncedHash,
            'evaluation' => $this->evaluation?->toArray(),
        ];
    }
}
