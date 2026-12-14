<?php

return [
    // The browser sees one origin (ADR-0006): no other site may read the API, so no path gets CORS headers (D-159). Without
    // this file Laravel's default answers `Access-Control-Allow-Origin: *` on every API route.
    'paths' => [],
    'allowed_methods' => [],
    'allowed_origins' => [],
    'allowed_origins_patterns' => [],
    'allowed_headers' => [],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
