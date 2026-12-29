<?php

$moncashBool = static function (mixed $value, bool $default): bool {
    if (is_bool($value)) {
        return $value;
    }

    if ($value === null || (is_string($value) && trim($value) === '')) {
        return $default;
    }

    return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
};

return [
    'config_version' => 2,

    /*
    |--------------------------------------------------------------------------
    | Sandbox mode
    |--------------------------------------------------------------------------
    |
    | When true, requests hit the MonCash sandbox environment. Set to false
    | in production to hit the live MonCash gateway.
    |
    | Parsed with pure PHP (no dependency on package classes) so that a
    | published config/moncash.php never breaks Laravel boot if the package
    | is removed later. Blank or invalid values (e.g. `MONCASH_SANDBOX=`)
    | safely keep sandbox mode enabled.
    |
    */

    'sandbox' => $moncashBool(env('MONCASH_SANDBOX', true), true),

    /*
    |--------------------------------------------------------------------------
    | Production guard
    |--------------------------------------------------------------------------
    |
    | When enabled, every MonCash call made while the application environment
    | is `production` and `sandbox` is true throws a MoncashException. This
    | prevents accidentally collecting "fake" sandbox payments in production.
    |
    */

    'forbid_sandbox_in_production' => $moncashBool(env('MONCASH_FORBID_SANDBOX_IN_PRODUCTION', false), false),

    /*
    |--------------------------------------------------------------------------
    | Credentials
    |--------------------------------------------------------------------------
    |
    | Your MonCash business application credentials. You can find these on
    | your MonCash business dashboard. `business_key` is optional and only
    | required for certain endpoints.
    |
    */

    'credentials' => [
        'client_id'    => env('MONCASH_CLIENT_ID'),
        'secret_key'   => env('MONCASH_SECRET_KEY'),
        'business_key' => env('MONCASH_BUSINESS_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | OAuth access token cache
    |--------------------------------------------------------------------------
    |
    | MonCash access tokens are short-lived (`expires_in` is ~59 seconds).
    | When enabled, the token is cached for `expires_in - ttl_buffer`
    | seconds and shared between requests / workers, and is invalidated
    | automatically when the gateway answers `401`.
    |
    | `store` selects the Laravel cache store (null = default store). Use a
    | shared store (redis, database, memcached...) in multi-server setups.
    |
    */

    'token_cache' => [
        'enabled'      => $moncashBool(env('MONCASH_TOKEN_CACHE', true), true),
        'store'        => env('MONCASH_CACHE_STORE') ?: null,
        'prefix'       => 'moncash:oauth_token',
        'ttl_buffer'   => 10, // seconds subtracted from `expires_in`
        'lock_seconds' => 10, // minimum anti-stampede lock wait (stores supporting locks only)
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP client
    |--------------------------------------------------------------------------
    |
    | `connect_timeout` and `timeout` are in seconds. `retries` is the number
    | of ADDITIONAL attempts made after a transient failure (network error,
    | HTTP 408, 429, 500, 502, 503 or 504). Transient retries are only applied
    | to idempotent endpoints (OAuth + lookups): `create_payment` and
    | `transfer` are never retried on network/5xx failures. (An HTTP `401`
    | revoked/expired bearer token is rejected before execution, so the client
    | refreshes the OAuth token and replays the request once.)
    |
    */

    'http' => [
        'connect_timeout' => (int) env('MONCASH_HTTP_CONNECT_TIMEOUT', 5),
        'timeout'         => (int) env('MONCASH_HTTP_TIMEOUT', 15),
        'retries'         => (int) env('MONCASH_HTTP_RETRIES', 2),
        'retry_wait'      => (int) env('MONCASH_HTTP_RETRY_WAIT', 200), // ms
    ],

    /*
    |--------------------------------------------------------------------------
    | Gateway timezone
    |--------------------------------------------------------------------------
    |
    | Timezone used to interpret the dates returned by MonCash (for example
    | `payment_token.created` / `payment_token.expired`) which do not carry
    | any timezone information. Null means the application timezone.
    |
    | Note: PaymentToken::expiresAt() / isExpired() do not depend on this
    | value — they rely on the token lifetime (expired - created) measured
    | from the moment the response was received.
    |
    */

    'gateway_timezone' => env('MONCASH_GATEWAY_TIMEZONE') ?: null,

    /*
    |--------------------------------------------------------------------------
    | Events
    |--------------------------------------------------------------------------
    |
    | Dispatch MoncashRequestSucceeded / MoncashRequestFailed /
    | MoncashAccessTokenIssued events for observability. Events never carry
    | credentials nor access tokens.
    |
    */

    'events' => $moncashBool(env('MONCASH_EVENTS', true), true),

    /*
    |--------------------------------------------------------------------------
    | Endpoints
    |--------------------------------------------------------------------------
    |
    | Hosts and paths for the MonCash gateway. You should rarely need to
    | change these unless MonCash updates their API.
    |
    */

    'endpoints' => [
        'live' => [
            'api'      => 'https://moncashbutton.digicelgroup.com/Api',
            'redirect' => 'https://moncashbutton.digicelgroup.com/Moncash-middleware',
        ],
        'sandbox' => [
            'api'      => 'https://sandbox.moncashbutton.digicelgroup.com/Api',
            'redirect' => 'https://sandbox.moncashbutton.digicelgroup.com/Moncash-middleware',
        ],
    ],

    'paths' => [
        'oauth'                => '/oauth/token',
        'create_payment'       => '/v1/CreatePayment',
        'retrieve_transaction' => '/v1/RetrieveTransactionPayment',
        'retrieve_order'       => '/v1/RetrieveOrderPayment',
        'transfer'             => '/v1/Transfert',
        'transfer_status'      => '/v1/PrefundedTransactionStatus',
        'prefunded_balance'    => '/v1/PrefundedBalance',
        'customer_status'      => '/v1/CustomerStatus',
        'redirect'             => '/Payment/Redirect?token=',
    ],
];
