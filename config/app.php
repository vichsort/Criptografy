<?php

return [
    'name' => env('APP_NAME', 'Criptografy'),
    // The API version, reported by GET /. It belongs to the code, not to the
    // deployment, so it is not read from the environment. On a release, bump
    // it here and in openapi.yaml (info.version and the GET / example);
    // OpenApiSpecTest fails while they differ.
    'version' => '1.0.0',
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://localhost'),
    'timezone' => 'UTC',
    'locale' => 'en',
    'fallback_locale' => 'en',
    'faker_locale' => 'en_US',
    'cipher' => 'AES-256-CBC',
    'key' => env('APP_KEY'),
    'previous_keys' => array_filter(
        explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
    ),
    // Requests per minute, per IP, on every route in the "api" group.
    'api_rate_limit' => (int) env('API_RATE_LIMIT', 60),
    // Maximum length of "input", in characters (not bytes), on every operation.
    'api_max_input_length' => (int) env('API_MAX_INPUT_LENGTH', 65536),
    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'file'),
    ],
];
