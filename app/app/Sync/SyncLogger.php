<?php

namespace App\Sync;

use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use App\Models\ProductSyncLog;

/**
 * Writes product_sync_logs rows. Call it inside the transaction that holds
 * the product's sync-state row lock: the attempt number (max + 1 per run and
 * SKU) is then assigned without races.
 */
final class SyncLogger
{
    /**
     * @param  ?array<string, mixed>  $request
     * @param  ?array<string, mixed>  $response
     */
    public function record(
        int $syncRunId,
        string $sku,
        SyncAction $action,
        SyncLogStatus $status,
        ?string $message = null,
        ?int $httpStatus = null,
        ?array $request = null,
        ?array $response = null,
    ): ProductSyncLog {
        $attempt = (int) ProductSyncLog::where('sync_run_id', $syncRunId)->where('sku', $sku)->max('attempt') + 1;

        return ProductSyncLog::create([
            'sync_run_id' => $syncRunId,
            'sku' => $sku,
            'action' => $action,
            'status' => $status,
            'attempt' => min($attempt, 255),
            'http_status' => $httpStatus,
            'message' => $message === null ? null : mb_substr($message, 0, 2000),
            'request_payload' => $request,
            'response_payload' => $response,
        ]);
    }
}
