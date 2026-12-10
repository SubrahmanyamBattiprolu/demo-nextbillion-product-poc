<?php

namespace App\Http\Resources\Mock;

use App\Models\ErpProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ErpProduct */
class ErpProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'description' => $this->description,
            'category' => $this->category,
            'brand' => $this->brand,
            'price' => $this->price,
            'currency' => $this->currency,
            'stock_quantity' => $this->stock_quantity,
            'status' => $this->status,
            'source_payload' => $this->source_payload,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
