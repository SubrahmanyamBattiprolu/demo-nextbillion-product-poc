<?php

/*
|--------------------------------------------------------------------------
| Mock ERP / eCommerce APIs (development only)
|--------------------------------------------------------------------------
|
| The mock APIs are served by this application under /api/mock/erp and
| /api/mock/ecommerce. They are registered only when "enabled" is true,
| which defaults to every environment except production.
|
*/

return [

    'enabled' => (bool) env('MOCK_APIS_ENABLED', env('APP_ENV', 'production') !== 'production'),

    // Base URL the app container uses to reach the mock APIs through nginx.
    // From the host the same APIs are available at http://localhost:8000.
    'base_url' => env('MOCK_API_BASE_URL', 'http://nginx'),

    /*
     | Signed webhooks sent by the mock ERP when a product is created, updated or
     | deleted. Off by default; enable in .env for a live demo.
     */
    'erp_webhooks' => [
        'enabled' => (bool) env('MOCK_ERP_WEBHOOKS_ENABLED', false),
        'url' => env('MOCK_ERP_WEBHOOK_URL', 'http://nginx/api/webhooks/erp/mock-erp-to-mock-store'),
        // Development-only shared secret; the seeder gives the mock integration the same one.
        'secret' => env('MOCK_ERP_WEBHOOK_SECRET', 'mock-erp-webhook-secret'),
    ],

    'pagination' => [
        'default_per_page' => 10,
        'max_per_page' => 100,
    ],

    'ecommerce' => [

        /*
         | Simulated destination failures. A request is rejected when it targets
         | one of these SKUs: the {sku} route parameter, or "sku" in the body of
         | a create request. Never applied when APP_ENV=production.
         |
         | MOCK_ECOMMERCE_FAIL_SKUS=ERP-0003,ERP-0007
         | MOCK_ECOMMERCE_FAIL_STATUS=503
         */
        'simulate_failures' => [
            'skus' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('MOCK_ECOMMERCE_FAIL_SKUS', ''))
            ))),
            'status' => (int) env('MOCK_ECOMMERCE_FAIL_STATUS', 503),
        ],
    ],

];
