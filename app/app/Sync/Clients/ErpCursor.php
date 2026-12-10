<?php

namespace App\Sync\Clients;

use App\Sync\ProductObservationRecorder;
use Illuminate\Support\Carbon;

/** A position in the ERP change feed: (updated_at, id), compared in that order. */
final class ErpCursor
{
    public function __construct(
        public readonly Carbon $updatedAt,
        public readonly int $id,
    ) {}

    public static function fromArray(array $value): ?self
    {
        $at = ProductObservationRecorder::timestamp($value['updated_at'] ?? null);

        return $at !== null && is_int($value['id'] ?? null) ? new self($at, $value['id']) : null;
    }

    public function after(self $other): bool
    {
        return $this->updatedAt->gt($other->updatedAt)
            || ($this->updatedAt->eq($other->updatedAt) && $this->id > $other->id);
    }

    public function equals(?self $other): bool
    {
        return $other !== null && $this->updatedAt->eq($other->updatedAt) && $this->id === $other->id;
    }

    /** @return array{updated_at: string, id: int} */
    public function toArray(): array
    {
        return ['updated_at' => $this->updatedAt->toIso8601String(), 'id' => $this->id];
    }
}
