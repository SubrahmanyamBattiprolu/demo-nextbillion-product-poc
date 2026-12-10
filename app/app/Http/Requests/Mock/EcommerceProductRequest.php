<?php

namespace App\Http\Requests\Mock;

use App\Enums\EcommerceProductStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (POST: required fields) and update (PUT/PATCH: partial) of a store product.
 * The SKU is the identifier and cannot be changed by an update.
 */
class EcommerceProductRequest extends FormRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $required = $creating ? 'required' : 'sometimes';

        return [
            'sku' => $creating
                ? ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('ecommerce_products', 'sku')]
                : ['prohibited'],
            'title' => [$required, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'price' => [$required, 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'inventory_quantity' => ['sometimes', 'integer', 'min:0'],
            'status' => ['sometimes', Rule::enum(EcommerceProductStatus::class)],
            'published_at' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
