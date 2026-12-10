<?php

namespace App\Models;

use App\Enums\ErpProductStatus;
use App\Observers\ErpProductWebhookObserver;
use Database\Factories\ErpProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A product in the mock ERP (sync source).
 */
#[Fillable([
    'sku', 'name', 'description', 'category', 'brand', 'price',
    'currency', 'stock_quantity', 'status', 'source_payload',
])]
#[ObservedBy(ErpProductWebhookObserver::class)]
class ErpProduct extends Model
{
    /** @use HasFactory<ErpProductFactory> */
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'stock_quantity' => 'integer',
            'status' => ErpProductStatus::class,
            'source_payload' => 'array',
        ];
    }

    /** The destination product with the same SKU, if it has been synced. */
    public function ecommerceProduct(): HasOne
    {
        return $this->hasOne(EcommerceProduct::class, 'sku', 'sku');
    }

    /** @return HasMany<ProductSyncLog, $this> */
    public function syncLogs(): HasMany
    {
        return $this->hasMany(ProductSyncLog::class);
    }
}
