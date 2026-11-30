<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => [
        'https://tokosancaka.com',
        'https://www.tokosancaka.com',
        'https://email.tokosancaka.com',
        'https://apps.tokosancaka.com',
    ],

    'allowed_origins_patterns' => [
        '/^https:\/\/([a-z0-9-]+\.)?tokosancaka\.com$/',
    ],

   'allowed_headers' => [
        'Accept',
        'Accept-Language',
        'Authorization',
        'Cache-Control',
        'Content-Type',
        'Origin',
        'Referer',
        'User-Agent',
        'X-Client-Platform',
        'X-Expo-Push-Token',
        'X-Requested-With',
    ],

    'exposed_headers' => [
        'X-RateLimit-Limit',
        'X-RateLimit-Remaining',
    ],

    'max_age' => 86400,

    'supports_credentials' => true,

];
