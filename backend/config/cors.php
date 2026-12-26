<?php

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PATCH', 'PUT', 'DELETE', 'OPTIONS'],
    'allowed_origins' => [env('PORTAL_FRONTEND_ORIGIN', 'http://localhost:3000')],
    'allowed_headers' => ['Accept', 'Content-Type', 'X-CSRF-TOKEN'],
    'supports_credentials' => true,
    'max_age' => 600,
];
