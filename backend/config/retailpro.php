<?php

return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    'seed_admin' => [
        'email' => env('RETAILPRO_SEED_ADMIN_EMAIL'),
        'name' => env('RETAILPRO_SEED_ADMIN_NAME'),
        'password' => env('RETAILPRO_SEED_ADMIN_PASSWORD'),
    ],
];
