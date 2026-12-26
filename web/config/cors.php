<?php

// No page of another website may call us from a visitor's browser. Laravel's own default opens api/* to all of them, but a
// token of the customer API (P74) belongs on a server, never in a browser. What browsers may read, the API's description
// and Domain Connect's public answers (P63), says so itself.

return [

    'paths' => [],

    'allowed_methods' => ['*'],

    'allowed_origins' => [],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
