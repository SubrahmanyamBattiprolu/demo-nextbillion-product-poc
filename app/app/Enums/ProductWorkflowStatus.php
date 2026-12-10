<?php

namespace App\Enums;

/**
 * Where one product stands in the sync workflow for one integration.
 * Independent of the scan (sync_runs) status.
 */
enum ProductWorkflowStatus: string
{
    /** Seen, not yet evaluated. */
    case New = 'new';
    /** A SyncProductJob is waiting to push it. */
    case Queued = 'queued';
    /** A job holds the lease and is pushing it. */
    case Processing = 'processing';
    /** The store has the latest source state (source_hash = synced_hash). */
    case Synced = 'synced';
    /** Changed, but update_filter rejected the change. Pending. */
    case Deferred = 'deferred';
    /** Not in the store, and create_policy rejected it. Pending. */
    case Skipped = 'skipped';
    /** The last push failed; a retry is scheduled. Pending. */
    case Retrying = 'retrying';
    /** Retries exhausted or a permanent error. Pending. */
    case Failed = 'failed';
    /** Missing from a completed full scan; a job will archive it in the store. */
    case PendingDeletion = 'pending_deletion';
    /** Archived in the store and tombstoned. Restored if it reappears in the ERP. */
    case Deleted = 'deleted';
}
