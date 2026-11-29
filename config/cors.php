<?php

return [
    'paths' => ['api/v1/*'],
    'allowed_methods' => ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => preg_split('/\s*,\s*/', trim((string) env('CORS_ALLOWED_ORIGINS', '')), -1, PREG_SPLIT_NO_EMPTY),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type'],
    'exposed_headers' => ['Allow', 'Retry-After'],
    'max_age' => 0,
    'supports_credentials' => false,
];
