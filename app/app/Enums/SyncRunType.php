<?php

namespace App\Enums;

enum SyncRunType: string
{
    case Full = 'full';
    case Incremental = 'incremental';
    /** Processing of one ERP webhook event. */
    case Webhook = 'webhook';
    /** Created by product-sync:retry-failed to group retried jobs. */
    case Retry = 'retry';
}
