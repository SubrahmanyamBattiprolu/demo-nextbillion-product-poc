<?php

namespace App\Http\Requests\Mock;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Query parameters shared by both mock product list endpoints.
 */
class ProductIndexRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.config('mock_apis.pagination.max_per_page')],
            'updated_since' => ['sometimes', 'date'],
            'status' => ['sometimes', 'string', 'max:20'],
            'include_deleted' => ['sometimes', 'boolean'],
        ];
    }

    public function perPage(): int
    {
        return (int) $this->validated('per_page', config('mock_apis.pagination.default_per_page'));
    }
}
