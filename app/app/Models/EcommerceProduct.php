<?php

namespace App\Models;

use App\Enums\EcommerceProductStatus;
use Database\Factories\EcommerceProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A product in the mock eCommerce store (sync destination).
 */
#[Fillable([
    'sku', 'title', 'description', 'price', 'currency',
    'inventory_quantity', 'status', 'source_payload', 'published_at',
])]
class EcommerceProduct extends Model
{
    /** @use HasFactory<EcommerceProductFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'inventory_quantity' => 'integer',
            'status' => EcommerceProductStatus::class,
            'source_payload' => 'array',
            'published_at' => 'datetime',
        ];
    }

    /** The ERP product with the same SKU, including soft-deleted ones. */
    public function erpProduct(): BelongsTo
    {
        return $this->belongsTo(ErpProduct::class, 'sku', 'sku')->withTrashed();
    }

    /** @return HasMany<ProductSyncLog, $this> */
    public function syncLogs(): HasMany
    {
        return $this->hasMany(ProductSyncLog::class);
    }
}
