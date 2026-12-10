<?php

namespace App\Http\Requests\Mock;

use App\Enums\ErpProductStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Create (POST: required fields) and update (PUT/PATCH: partial) of an ERP product.
 * The SKU is the identifier and cannot be changed by an update.
 */
class ErpProductRequest extends FormRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $required = $creating ? 'required' : 'sometimes';

        return [
            'sku' => $creating
                ? ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('erp_products', 'sku')]
                : ['prohibited'],
            'name' => [$required, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:100'],
            'price' => [$required, 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'stock_quantity' => ['sometimes', 'integer', 'min:0'],
            'status' => ['sometimes', Rule::enum(ErpProductStatus::class)],
            'source_payload' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
