<?php

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    // Batasi hanya domain dan subdomain resmi ekosistem Sancaka
    'allowed_origins' => [
        'https://tokosancaka.com',
        'https://www.tokosancaka.com',
        'https://email.tokosancaka.com',
        'https://apps.tokosancaka.com',
        'https://bot.tokosancaka.com',
        'https://ai.tokosancaka.com',
    ],

    'allowed_origins_patterns' => [
        '/^https:\/\/([a-z0-9-]+\.)?tokosancaka\.com$/',
    ],

    // Daftar header resmi yang dikirim aplikasi Expo Android & Web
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
        'X-Requested-With',
        'X-CSRF-TOKEN',
    ],

    'exposed_headers' => [
        'X-RateLimit-Limit',
        'X-RateLimit-Remaining',
    ],

    // Cache preflight OPTIONS selama 24 jam agar tidak membebani server
    'max_age' => 86400,

    // Wajib true jika menggunakan Sanctum cookie / credential lintas subdomain
    'supports_credentials' => true,

];
