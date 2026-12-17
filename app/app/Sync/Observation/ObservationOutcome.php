<?php

namespace App\Sync\Observation;

/** What an observation led to when no new job was needed. */
enum ObservationOutcome
{
    /** A later ERP read is already recorded. */
    case Stale;

    /** A job that is already queued will push it. */
    case Coalesced;

    /** Not pushed: unchanged, held back by a filter, or waiting after a failure. */
    case NotPushed;
}
