<?php

namespace App\Http\Controllers\Mock;

use App\Http\Controllers\Controller;
use App\Http\Requests\Mock\EcommerceProductRequest;
use App\Http\Requests\Mock\ProductIndexRequest;
use App\Http\Resources\Mock\EcommerceProductResource;
use App\Services\Mock\EcommerceProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Mock eCommerce product API (sync destination). Products are addressed by SKU.
 * Removal is a hard delete. Failures can be simulated per SKU, see
 * App\Http\Middleware\SimulateEcommerceFailures.
 */
class EcommerceProductController extends Controller
{
    public function __construct(private readonly EcommerceProductService $products) {}

    /** GET /api/mock/ecommerce/products?page=&per_page=&updated_since=&status= */
    public function index(ProductIndexRequest $request): AnonymousResourceCollection
    {
        return EcommerceProductResource::collection(
            $this->products->paginate($request->validated(), $request->perPage())
        );
    }

    public function show(string $sku): EcommerceProductResource
    {
        return new EcommerceProductResource($this->products->find($sku));
    }

    public function store(EcommerceProductRequest $request): JsonResponse
    {
        return (new EcommerceProductResource($this->products->create($request->validated(), $request->all())))
            ->response()->setStatusCode(201);
    }

    public function update(EcommerceProductRequest $request, string $sku): EcommerceProductResource
    {
        return new EcommerceProductResource($this->products->update($sku, $request->validated(), $request->all()));
    }

    public function destroy(string $sku): Response
    {
        $this->products->delete($sku);

        return response()->noContent();
    }
}
