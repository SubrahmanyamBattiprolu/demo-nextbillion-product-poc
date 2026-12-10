<?php

namespace App\Http\Controllers\Mock;

use App\Http\Controllers\Controller;
use App\Http\Requests\Mock\ErpProductRequest;
use App\Http\Requests\Mock\ProductIndexRequest;
use App\Http\Resources\Mock\ErpProductResource;
use App\Models\ErpProduct;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Mock ERP product API (sync source). Products are addressed by SKU.
 * Removal is a soft delete: pass include_deleted=1 to list removed products.
 */
class ErpProductController extends Controller
{
    /**
     * GET /api/mock/erp/products?page=&per_page=&updated_since=&status=&include_deleted=
     */
    public function index(ProductIndexRequest $request): AnonymousResourceCollection
    {
        $query = ErpProduct::query()
            ->when($request->boolean('include_deleted'), fn ($q) => $q->withTrashed())
            ->when($request->validated('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->validated('updated_since'), fn ($q, $since) => $q->where('updated_at', '>=', Carbon::parse($since)))
            ->orderBy('id');

        return ErpProductResource::collection(
            $query->paginate($request->perPage())->withQueryString()
        );
    }

    /**
     * GET /api/mock/erp/products/changes?updated_after=&after_id=&limit=
     *
     * Change feed for incremental sync: every product, including soft-deleted
     * ones (deleted_at set), with (updated_at, id) greater than the cursor,
     * ordered by updated_at then id. Paging by that pair never skips a product:
     * a product updated during the read moves to a later position.
     */
    public function changes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'updated_after' => ['sometimes', 'date'],
            'after_id' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.config('mock_apis.pagination.max_per_page')],
        ]);
        $limit = (int) ($validated['limit'] ?? config('mock_apis.pagination.default_per_page'));
        $afterId = (int) ($validated['after_id'] ?? 0);

        $rows = ErpProduct::withTrashed()
            ->when($validated['updated_after'] ?? null, function ($q, $after) use ($afterId) {
                $after = Carbon::parse($after);
                $q->where(fn ($q) => $q->where('updated_at', '>', $after)
                    ->orWhere(fn ($q) => $q->where('updated_at', '=', $after)->where('id', '>', $afterId)));
            })
            ->orderBy('updated_at')->orderBy('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $last = $rows->last();

        return response()->json([
            'data' => ErpProductResource::collection($rows)->resolve(),
            'meta' => [
                'limit' => $limit,
                'has_more' => $hasMore,
                'next_cursor' => $last ? ['updated_at' => $last->updated_at->toIso8601String(), 'id' => $last->id] : null,
            ],
        ]);
    }

    /** GET /api/mock/erp/products/{sku}?include_deleted=1 */
    public function show(Request $request, string $sku): ErpProductResource
    {
        return new ErpProductResource(
            ErpProduct::when($request->boolean('include_deleted'), fn ($q) => $q->withTrashed())
                ->where('sku', $sku)->firstOrFail()
        );
    }

    public function store(ErpProductRequest $request): JsonResponse
    {
        $product = ErpProduct::create($request->validated());

        return (new ErpProductResource($product->refresh()))->response()->setStatusCode(201);
    }

    public function update(ErpProductRequest $request, string $sku): ErpProductResource
    {
        $product = $this->find($sku);
        $product->update($request->validated());

        return new ErpProductResource($product);
    }

    public function destroy(string $sku): Response
    {
        $this->find($sku)->delete();

        return response()->noContent();
    }

    private function find(string $sku): ErpProduct
    {
        return ErpProduct::where('sku', $sku)->firstOrFail();
    }
}
