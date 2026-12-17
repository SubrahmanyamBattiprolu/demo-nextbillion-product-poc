<?php

namespace App\Http\Controllers\Mock;

use App\Http\Controllers\Controller;
use App\Http\Requests\Mock\ErpChangesRequest;
use App\Http\Requests\Mock\ErpProductRequest;
use App\Http\Requests\Mock\ProductIndexRequest;
use App\Http\Resources\Mock\ErpProductResource;
use App\Services\Mock\ErpProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Mock ERP product API (sync source). Products are addressed by SKU.
 * Removal is a soft delete: pass include_deleted=1 to list removed products.
 */
class ErpProductController extends Controller
{
    public function __construct(private readonly ErpProductService $products) {}

    /** GET /api/mock/erp/products?page=&per_page=&updated_since=&status=&include_deleted= */
    public function index(ProductIndexRequest $request): AnonymousResourceCollection
    {
        return ErpProductResource::collection(
            $this->products->paginate($request->validated(), $request->perPage(), $request->boolean('include_deleted'))
        );
    }

    /** GET /api/mock/erp/products/changes?updated_after=&after_id=&limit= (see ErpProductService::changes) */
    public function changes(ErpChangesRequest $request): JsonResponse
    {
        $page = $this->products->changes($request->updatedAfter(), $request->afterId(), $request->limit());

        return response()->json([
            'data' => ErpProductResource::collection($page['rows'])->resolve(),
            'meta' => [
                'limit' => $request->limit(),
                'has_more' => $page['has_more'],
                'next_cursor' => $page['next_cursor'],
            ],
        ]);
    }

    /** GET /api/mock/erp/products/{sku}?include_deleted=1 */
    public function show(Request $request, string $sku): ErpProductResource
    {
        return new ErpProductResource($this->products->find($sku, $request->boolean('include_deleted')));
    }

    public function store(ErpProductRequest $request): JsonResponse
    {
        return (new ErpProductResource($this->products->create($request->validated())))
            ->response()->setStatusCode(201);
    }

    public function update(ErpProductRequest $request, string $sku): ErpProductResource
    {
        return new ErpProductResource($this->products->update($sku, $request->validated()));
    }

    public function destroy(string $sku): Response
    {
        $this->products->delete($sku);

        return response()->noContent();
    }
}
