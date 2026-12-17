<?php

namespace App\Http\Requests\Mock;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Query parameters of the mock ERP change feed.
 */
class ErpChangesRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'updated_after' => ['sometimes', 'date'],
            'after_id' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.config('mock_apis.pagination.max_per_page')],
        ];
    }

    public function updatedAfter(): ?string
    {
        return $this->validated('updated_after');
    }

    public function afterId(): int
    {
        return (int) $this->validated('after_id', 0);
    }

    public function limit(): int
    {
        return (int) $this->validated('limit', config('mock_apis.pagination.default_per_page'));
    }
}
