<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    // "/" too: the frontend reads the API status and version from it.
    'paths' => ['api/*', '/'],

    'allowed_methods' => ['*'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    // Lets the frontend read the rate limit: the exact cooldown after a 429,
    // and how many requests are left before it.
    'exposed_headers' => ['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'],

    // Seconds the browser may cache a preflight, so each operation costs one
    // request instead of two. Browsers cap it (Chromium at 2 hours).
    'max_age' => 86400,

    'supports_credentials' => false,

];
