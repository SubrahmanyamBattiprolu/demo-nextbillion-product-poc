<?php

namespace App\Models;

use App\Enums\SyncAction;
use App\Enums\SyncLogStatus;
use Database\Factories\ProductSyncLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'sync_run_id', 'erp_product_id', 'ecommerce_product_id', 'sku', 'action', 'status',
    'attempt', 'http_status', 'message', 'request_payload', 'response_payload',
])]
class ProductSyncLog extends Model
{
    /** @use HasFactory<ProductSyncLogFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'action' => SyncAction::class,
            'status' => SyncLogStatus::class,
            'attempt' => 'integer',
            'http_status' => 'integer',
            'request_payload' => 'array',
            'response_payload' => 'array',
        ];
    }

    /** @return BelongsTo<SyncRun, $this> */
    public function syncRun(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class);
    }

    /** @return BelongsTo<ErpProduct, $this> */
    public function erpProduct(): BelongsTo
    {
        return $this->belongsTo(ErpProduct::class)->withTrashed();
    }

    /** @return BelongsTo<EcommerceProduct, $this> */
    public function ecommerceProduct(): BelongsTo
    {
        return $this->belongsTo(EcommerceProduct::class);
    }
}
