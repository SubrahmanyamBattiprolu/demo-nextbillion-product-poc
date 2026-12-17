<?php

namespace App\Http\Controllers;

use App\Services\DummyJson\DummyJsonExporter;
use Illuminate\Http\JsonResponse;

/** Exports dummyjson.com collections to JSON files; see DummyJsonExporter. */
class ProductsController extends Controller
{
    public function __construct(private readonly DummyJsonExporter $exporter) {}

    public function getProducts(): JsonResponse
    {
        return response()->json($this->exporter->export('products')->toArray());
    }

    public function getOrders(): JsonResponse
    {
        return response()->json($this->exporter->export('orders')->toArray());
    }
}
