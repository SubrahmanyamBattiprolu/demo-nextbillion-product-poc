<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Development-only: makes the mock eCommerce API fail for configured SKUs
 * (config mock_apis.ecommerce.simulate_failures). Matches the {sku} route
 * parameter, or "sku" in the request body of a create. Has no effect in
 * production, even if SKUs are configured.
 */
class SimulateEcommerceFailures
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->isProduction()) {
            return $next($request);
        }

        $failSkus = (array) config('mock_apis.ecommerce.simulate_failures.skus', []);
        if ($failSkus === []) {
            return $next($request);
        }

        $sku = $request->route('sku') ?? ($request->isMethod('post') ? $request->input('sku') : null);

        if (is_string($sku) && in_array($sku, $failSkus, true)) {
            $status = (int) config('mock_apis.ecommerce.simulate_failures.status', 503);
            if ($status < 400 || $status > 599) {
                $status = 503;
            }

            return response()->json([
                'message' => "Simulated destination failure for SKU {$sku}.",
                'simulated' => true,
                'sku' => $sku,
            ], $status);
        }

        return $next($request);
    }
}
