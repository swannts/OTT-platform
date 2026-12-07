<?php

return [
    'enabled' => filter_var(env('SSLCOMMERZ_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'sandbox' => filter_var(env('SSLCOMMERZ_SANDBOX', true), FILTER_VALIDATE_BOOLEAN),
    'store_id' => env('SSLCOMMERZ_STORE_ID', ''),
    'store_password' => env('SSLCOMMERZ_STORE_PASSWORD', ''),
    'sandbox_store_id' => env('SSLCOMMERZ_SANDBOX_STORE_ID', ''),
    'sandbox_store_password' => env('SSLCOMMERZ_SANDBOX_STORE_PASSWORD', ''),
    'live_store_id' => env('SSLCOMMERZ_LIVE_STORE_ID', ''),
    'live_store_password' => env('SSLCOMMERZ_LIVE_STORE_PASSWORD', ''),
    'currency' => strtoupper((string) env('SSLCOMMERZ_CURRENCY', 'BDT')),
    'default_country' => env('OTT_DEFAULT_COUNTRY', 'Bangladesh'),
    'timezone' => env('OTT_DISPLAY_TIMEZONE', 'Asia/Dhaka'),
    'sandbox_base_url' => 'https://sandbox.sslcommerz.com',
    'live_base_url' => 'https://securepay.sslcommerz.com',
];
