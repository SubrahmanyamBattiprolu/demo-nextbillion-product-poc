<?php

namespace App\Sync\Erp;

/** What a valid record of one ERP resource looks like. */
interface ErpRecordRules
{
    /** Singular name for error messages, e.g. "product". */
    public function name(): string;

    /** The field that identifies a record, e.g. "sku". */
    public function keyField(): string;

    /**
     * Why the record is invalid, or null when it is valid. A valid record has a
     * positive integer id and a non-empty string key.
     */
    public function error(mixed $record, bool $allowDeleted = false): ?string;
}
