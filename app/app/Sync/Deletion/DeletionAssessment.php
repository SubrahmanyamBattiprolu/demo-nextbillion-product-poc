<?php

namespace App\Sync\Deletion;

/** The products a run could delete, sorted by what may happen to them. */
final readonly class DeletionAssessment
{
    /**
     * @param  list<string>  $candidates  SKUs to delete
     * @param  array<string, string>  $excluded  SKU => why it is left alone
     * @param  list<string>  $pending  SKUs whose deletion is already scheduled
     * @param  int  $inScope  products the threshold percentage is measured against
     * @param  int  $counted  deletions counted against the threshold
     */
    public function __construct(
        public array $candidates,
        public array $excluded,
        public array $pending,
        public int $inScope,
        public int $counted,
    ) {}

    public function isEmpty(): bool
    {
        return $this->candidates === [] && $this->excluded === [] && $this->pending === [];
    }
}
