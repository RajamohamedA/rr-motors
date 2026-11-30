<?php

return [

    /*
    | Cross-Origin Resource Sharing (CORS). The mobile app calls /api/* with
    | a bearer token (no cookies), so any origin may call the API.
    */
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
