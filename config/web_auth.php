<?php

declare(strict_types=1);

$defaultOrigins = env('APP_ENV') === 'production'
    ? []
    : [
        'http://localhost:4200',
        'http://127.0.0.1:4200',
        'https://localhost:4200',
        'https://127.0.0.1:4200',
        'capacitor://localhost',
        'http://localhost',
        'https://localhost',
    ];

$origins = env('WEB_FRONTEND_ORIGINS', env('FRONTEND_URL'));
$allowedOrigins = is_string($origins) && trim($origins) !== ''
    ? array_values(array_filter(array_map(static fn (string $origin): string => rtrim(trim($origin), '/'), explode(',', $origins))))
    : $defaultOrigins;

if (env('APP_ENV') === 'production') {
    foreach ($allowedOrigins as $origin) {
        if (parse_url($origin, PHP_URL_SCHEME) !== 'https' && $origin !== 'capacitor://localhost') {
            throw new RuntimeException('Los origenes de autenticacion web de produccion deben usar HTTPS.');
        }
    }
}

if (env('APP_ENV') === 'desktop') {
    $desktopOrigin = rtrim((string) env('APP_URL', ''), '/');
    if ($desktopOrigin !== '') {
        $allowedOrigins[] = $desktopOrigin;
    }
}

return [
    'transport_header' => 'X-Auth-Transport',
    'transport_value' => 'cookie',
    'allowed_origins' => $allowedOrigins,
    'cookie' => [
        'path' => '/api',
        'domain' => env('WEB_COOKIE_DOMAIN') ?: null,
        'secure' => (bool) env('WEB_COOKIE_SECURE', env('APP_ENV') === 'production'),
        'same_site' => strtolower((string) env('WEB_COOKIE_SAME_SITE', 'lax')),
        'business_access' => 'facturacion_web_access',
        'business_refresh' => 'facturacion_web_refresh',
        'portal_access' => 'facturacion_portal_access',
        'portal_refresh' => 'facturacion_portal_refresh',
    ],
];
