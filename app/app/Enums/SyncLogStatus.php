<?php

namespace App\Enums;

enum SyncLogStatus: string
{
    case Success = 'success';
    case Failed = 'failed';
    case Skipped = 'skipped';
    /** A decision was made and work was scheduled (e.g. a deletion). */
    case Pending = 'pending';
}
