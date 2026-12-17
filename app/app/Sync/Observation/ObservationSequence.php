<?php

namespace App\Sync\Observation;

use Illuminate\Support\Facades\DB;

/**
 * Database-issued tickets that order ERP reads.
 *
 * Take a ticket immediately before an ERP request. Every change the ERP made
 * before that moment is visible to the read, and any later change produces a
 * later read (next page, feed run, webhook) with a higher ticket. So the
 * observation with the highest ticket is always the most current one, whatever
 * the ERP's or this server's clocks say. Must be called outside a transaction.
 */
final class ObservationSequence
{
    public function next(): int
    {
        $id = (int) DB::table('sync_observation_sequence')->insertGetId([]);
        // Only the counter matters; keep the table tiny.
        if ($id % 500 === 0) {
            DB::table('sync_observation_sequence')->where('id', '<', $id)->delete();
        }

        return $id;
    }
}
