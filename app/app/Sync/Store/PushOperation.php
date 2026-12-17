<?php

namespace App\Sync\Store;

/** What a push did in the store. */
enum PushOperation: string
{
    case Created = 'created';
    case Updated = 'updated';

    /** An update fell back to a create: the product was missing. */
    case CreatedMissing = 'created_missing';

    /** A create fell back to an update: the SKU already existed. */
    case UpdatedExisting = 'updated_existing';

    case Archived = 'archived';

    /** A deletion found nothing to archive. */
    case AlreadyAbsent = 'already_absent';

    public function created(): bool
    {
        return $this === self::Created || $this === self::CreatedMissing;
    }
}
