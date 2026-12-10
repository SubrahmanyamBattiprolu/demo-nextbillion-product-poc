<?php

namespace App\Sync\Decisions;

enum SyncDecision: string
{
    /** Not in the store yet; create_policy allows it. */
    case Create = 'create';

    /** In the store and changed; update_filter or bypass_filter allows it. */
    case Update = 'update';

    /** In the store and source_hash equals synced_hash. Nothing to do. */
    case SkipUnchanged = 'skip_unchanged';

    /** In the store and changed, but update_filter rejects it. Stays pending. */
    case DeferUpdate = 'defer_update';

    /** Not in the store and create_policy rejects it. Stays pending. */
    case SkipCreate = 'skip_create';

    /** Whether the product should be sent to the store. */
    public function pushes(): bool
    {
        return $this === self::Create || $this === self::Update;
    }
}
