<?php

$origins = array_filter(array_map('trim', explode(',', env(
    'API_ALLOWED_ORIGINS',
    env('FRONTEND_URL', 'http://localhost:3000'),
))));

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_values($origins),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Marketplace-Key'],
    'exposed_headers' => [],
    'max_age' => 600,
    'supports_credentials' => false,
];
