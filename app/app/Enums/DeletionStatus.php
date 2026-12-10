<?php

namespace App\Enums;

/** Outcome of absence-based deletion for one sync run. */
enum DeletionStatus: string
{
    /** Deletion is disabled for the integration. */
    case Disabled = 'disabled';
    /** Every product in scope was seen; nothing to delete. */
    case NoCandidates = 'no_candidates';
    /** Candidates were within the threshold and scheduled for deletion. */
    case Scheduled = 'scheduled';
    /** The threshold was exceeded: nothing deleted, report written, needs approval. */
    case Review = 'deletion_review';
    /** A run in review was approved and its candidates scheduled. */
    case Approved = 'approved';
}
