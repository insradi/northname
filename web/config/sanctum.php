<?php

// Tokens of the customer API (P74, App\Api). Sanctum makes and checks them. A browser that is signed in never counts as a
// token, so there are no "stateful" domains, no other guard and no cookie route.

return [

    'stateful' => [],

    'guard' => [],

    // Each token has an end of its own, if any (api_tokens.expires_at).
    'expiration' => null,

    // Makes a token that ended up in somebody's code or logs easy to find.
    'token_prefix' => 'api_',

    // App\Api\Tokens\TokenUse notes when a token was used, together with where from.
    'last_used_at' => false,

    'routes' => false,

];
