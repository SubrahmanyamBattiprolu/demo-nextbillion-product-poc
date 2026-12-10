<?php

namespace App\Http\Controllers\Mock;

use App\Http\Controllers\Controller;
use App\Http\Requests\Mock\EcommerceProductRequest;
use App\Http\Requests\Mock\ProductIndexRequest;
use App\Http\Resources\Mock\EcommerceProductResource;
use App\Models\EcommerceProduct;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Mock eCommerce product API (sync destination). Products are addressed by SKU.
 * Removal is a hard delete. Failures can be simulated per SKU, see
 * App\Http\Middleware\SimulateEcommerceFailures.
 */
class EcommerceProductController extends Controller
{
    /**
     * GET /api/mock/ecommerce/products?page=&per_page=&updated_since=&status=
     */
    public function index(ProductIndexRequest $request): AnonymousResourceCollection
    {
        $query = EcommerceProduct::query()
            ->when($request->validated('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->validated('updated_since'), fn ($q, $since) => $q->where('updated_at', '>=', Carbon::parse($since)))
            ->orderBy('id');

        return EcommerceProductResource::collection(
            $query->paginate($request->perPage())->withQueryString()
        );
    }

    public function show(string $sku): EcommerceProductResource
    {
        return new EcommerceProductResource($this->find($sku));
    }

    public function store(EcommerceProductRequest $request): JsonResponse
    {
        $product = EcommerceProduct::create([
            ...$request->validated(),
            'source_payload' => $request->all(),
        ]);

        return (new EcommerceProductResource($product->refresh()))->response()->setStatusCode(201);
    }

    public function update(EcommerceProductRequest $request, string $sku): EcommerceProductResource
    {
        $product = $this->find($sku);
        $product->update([
            ...$request->validated(),
            'source_payload' => $request->all(),
        ]);

        return new EcommerceProductResource($product);
    }

    public function destroy(string $sku): Response
    {
        $this->find($sku)->delete();

        return response()->noContent();
    }

    private function find(string $sku): EcommerceProduct
    {
        return EcommerceProduct::where('sku', $sku)->firstOrFail();
    }
}
