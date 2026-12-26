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

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => [
        'http://localhost:3000',
        'http://localhost:3001',
        'http://localhost:3003',
        'http://localhost:5173',
        'http://localhost:5174',
        'http://localhost:8080',
        // Site public de l'agence (vhost séparé, port 9900).
        'http://79.143.180.186:9900',
        'https://malysiacar.ma',
        'https://www.malysiacar.ma',
    ],

    // Dev: any port on localhost / 127.0.0.1 (avoids CORS breaks when Vite port changes)
    'allowed_origins_patterns' => [
        '#^http://localhost(:\d+)?$#',
        '#^http://127\.0\.0\.1(:\d+)?$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition', 'X-Document-Id', 'X-Document-Sha256'],

    'max_age' => 0,

    'supports_credentials' => true,

];
