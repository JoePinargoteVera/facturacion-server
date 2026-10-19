<?php

declare(strict_types=1);

$originConfiguration = env('WEB_FRONTEND_ORIGINS', env('FRONTEND_URL'));
$origins = is_string($originConfiguration) && trim($originConfiguration) !== ''
    ? array_values(array_filter(array_map(static fn (string $origin): string => rtrim(trim($origin), '/'), explode(',', $originConfiguration))))
    : (env('APP_ENV') === 'production' ? [] : [
        'http://localhost:4200',
        'http://127.0.0.1:4200',
        'https://localhost:4200',
        'https://127.0.0.1:4200',
        'capacitor://localhost',
        'http://localhost',
        'https://localhost',
    ]);

if (env('APP_ENV') === 'production') {
    foreach ($origins as $origin) {
        if (parse_url($origin, PHP_URL_SCHEME) !== 'https' && $origin !== 'capacitor://localhost') {
            throw new RuntimeException('Los origenes web de produccion deben usar HTTPS.');
        }
    }
}

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $origins,
    'allowed_origins_patterns' => [],
    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'Idempotency-Key',
        'X-Auth-Transport',
        'X-Requested-With',
    ],
    'exposed_headers' => ['X-Request-Id'],
    'max_age' => 600,
    'supports_credentials' => true,
];
