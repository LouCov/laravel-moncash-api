<p align="center">
    <img src="https://raw.githubusercontent.com/LouCov/laravel-moncash-api/main/.github/assets/logo.png" alt="loucov"/>
</p>


# Laravel MonCash API

A Laravel package to integrate the Digicel Haiti **MonCash** payment gateway:
create payments, verify callbacks/webhooks, look up transactions, and send
transfers — behind a clean, testable API.


## Highlights

- **Short-lived OAuth token cache (`~59s`)** — respects `expires_in` minus a safety buffer, uses an anti-stampede cache lock, and automatically invalidates + refreshes the token on `401`.
- **Safe HTTP retry policy** — retries transient network errors and HTTP `408`, `429`, `500`, `502`, `503` or `504` only for OAuth and read operations, including prefunded lookups. `CreatePayment` and `Transfert` are never retried on network or `5xx` failures and report `isRetryable() === false` once sent (an HTTP `401` expired/revoked bearer token, rejected before gateway execution, refreshes the token conditionally and replays once).
- **Timezone-safe `PaymentToken` expiry** — computes effective expiration from the token lifetime (`expired - created`) anchored on the response receipt time, with configurable redirect leeway (`isExpired(60)`).
- **Strict HTG verification helpers** — refuses fractional gourde amounts instead of silently truncating them, validates callback identifiers, and provides `$tx->matches($orderId, $amount, $transactionId)`.
- **Sanitized error diagnostics & events** — redacts secrets in `context()`, preserves a clean `body_excerpt` when MonCash returns non-JSON HTML `500` pages, and dispatches Laravel events for observability.
- **First-class testing & health check** — `MoncashGateway` contract, `MoncashApi::fake()` in-memory fake with assertions, and `php artisan moncash:health`.


## Installation

```bash
composer require loucov/laravel-moncash-api
```

Laravel auto-discovers the service provider and the `MoncashApi` facade. No
manual registration is needed.

**Everything is wired up automatically.** During the `package:discover` step
that Laravel runs after every `composer install` / `composer update`, the package:

- publishes `config/moncash.php` to your application (only if it doesn't exist yet)
- appends its core environment variables to your `.env` and `.env.example` files

Environment file updates are **idempotent**, **atomic** (temp file + `rename()`), and
**permission-preserving**.

After installation, fill in the required values in your `.env` file:

```dotenv
MONCASH_CLIENT_ID=your-client-id    # required
MONCASH_SECRET_KEY=your-secret-key  # required
MONCASH_SANDBOX=true                # required — flip to `false` for live mode
```

> `MONCASH_SANDBOX` defaults to `true` so fresh installs (or an accidentally
> blank `MONCASH_SANDBOX=`) always point at the sandbox gateway. Only explicit
> falsy values (`false`, `0`, `off`, `no`) switch to live mode.

Custom API and redirect base URLs must use HTTPS and include a valid host.
Keep credentials, query strings and fragments out of the base URLs. Endpoint
paths must begin with `/`.

To re-run the installer manually (for example on a fresh clone):

```bash
php artisan moncash:install
```

### Publishing the config

```bash
# publish (skip if the file already exists)
php artisan vendor:publish --tag=moncash-config

# overwrite an existing published config
php artisan vendor:publish --tag=moncash-config --force
```

### Environment variables

#### Core variables (seeded automatically)

| Variable | Required | Default | Purpose |
|---|---|---|---|
| `MONCASH_CLIENT_ID` | **yes** | — | OAuth client id |
| `MONCASH_SECRET_KEY` | **yes** | — | OAuth client secret |
| `MONCASH_SANDBOX` | **yes** | `true` | `true` for sandbox, `false` for live |
| `MONCASH_BUSINESS_KEY` | no | — | Optional business key |
| `MONCASH_HTTP_TIMEOUT` | no | `15` | HTTP response timeout (seconds) |
| `MONCASH_HTTP_RETRIES` | no | `2` | Additional attempts on transient failures (idempotent endpoints only) |
| `MONCASH_HTTP_RETRY_WAIT` | no | `200` | Wait between retries (ms) |

#### Optional advanced variables

| Variable | Default | Purpose |
|---|---|---|
| `MONCASH_FORBID_SANDBOX_IN_PRODUCTION` | `false` | Throw if `APP_ENV=production` while `MONCASH_SANDBOX=true` |
| `MONCASH_TOKEN_CACHE` | `true` | Cache the OAuth access token for `expires_in - 10s` |
| `MONCASH_CACHE_STORE` | `null` | Laravel cache store for OAuth tokens (`null` = default store) |
| `MONCASH_HTTP_CONNECT_TIMEOUT` | `5` | TCP/TLS connection timeout (seconds) |
| `MONCASH_GATEWAY_TIMEZONE` | `null` | Timezone used by `PaymentToken::createdAt()` / `expiredAt()` |
| `MONCASH_EVENTS` | `true` | Dispatch observability events on requests and token issuance |


## Health Check

Verify your credentials and check whether the MonCash gateway is reachable:

```bash
php artisan moncash:health
php artisan moncash:health --json
```


## Uninstallation

Running `composer remove loucov/laravel-moncash-api` **preserves** your
`config/moncash.php` and `.env` variables so customised settings or
credentials are never wiped accidentally. (If an older version had registered
the legacy `pre-package-uninstall` Composer hook, only that hook entry is
removed.)

If you explicitly want to delete `config/moncash.php` and all recognised
`MONCASH_*` variables from `.env` and `.env.example`, run:

```bash
php artisan moncash:uninstall
```


## Compatibility

| Laravel | Minimum PHP version |
|---|---|
| 12 | 8.2 |
| 13 | 8.3 |

These are the minimum versions for applications using the package. The current
development lock file requires PHP 8.4.1 or later for a local `composer install`.


## Usage

You can resolve the gateway via the **contract** (recommended for testability),
the **facade**, or the concrete `MoncashApi` class.

### 1. Dependency injection (`MoncashGateway` contract)

```php
use LouCov\LaravelMonCashApi\Contracts\MoncashGateway;

public function checkout(MoncashGateway $moncash)
{
    $response = $moncash->payment(1000, 'ORDER-123');

    return redirect()->away($response->redirectUrl);
}
```

### 2. Facade

```php
use LouCov\LaravelMonCashApi\Facades\MoncashApi;

$response = MoncashApi::payment(1000, 'ORDER-123');

return redirect()->away($response->redirectUrl);
```

### Upgrading from v3

Update custom `MoncashGateway` implementations to include `transferStatus`,
`prefundedBalance`, and `customerStatus`.

Review `MONCASH_SANDBOX` before deploying. If an unversioned configuration cache
selects live mode, the package blocks requests unless the system environment
explicitly confirms live mode. Laravel skips loading `.env` when configuration
is cached. Set the intended value, migrate the published config while preserving
custom settings, rebuild the cache with `php artisan config:cache` and verify
the reported environment with `php artisan moncash:health`.

### 3. Container resolution

```php
$moncash = app(\LouCov\LaravelMonCashApi\Contracts\MoncashGateway::class);
$response = $moncash->payment(1000, 'ORDER-123');
```

---

### Available methods

Order IDs, transaction IDs and transfer references must have no leading or
trailing whitespace. Identifier comparisons preserve leading zeroes.

When supplied, the top-level MonCash response `mode` must match the configured
environment and `status` must be `202` for payment creation or `200` for other
business operations. A mismatch raises `MoncashRequestException` with the actual
HTTP status, even on HTTP success.

#### `payment(mixed $amount, string $orderId): PaymentResponse`

Create a new payment request on MonCash. MonCash only accepts **whole HTG
amounts** (positive integers). Fractional values (e.g. `150.99`, `'150.99'`)
and non-numeric values (e.g. booleans like `true`) are explicitly rejected with
an `InvalidArgumentException` — even when called from PHP files without
`declare(strict_types=1)` or when constructing `Order` directly.

> **One session per order:** Every call to `payment()` creates a new hosted
> checkout token on MonCash, and MonCash provides no cancellation endpoint.
> Persist `$payment->redirectUrl` and `$payment->paymentToken->expiresAt()` on
> your payment record (inside a database row lock) and reuse the existing URL
> while `!$token->isExpired(60)` instead of creating a new session on every click.

```php
$payment = $moncash->payment(1000, 'ORDER-123');

$payment->redirectUrl;      // string  — redirect the customer here
$payment->token();          // string  — shortcut to $payment->paymentToken->token
$payment->mode;             // string  — 'sandbox' | 'live'
$payment->path;             // string  — gateway path used
$payment->timestamp;        // int     — gateway timestamp
$payment->toArray();        // array   — structured response body
$payment->raw;              // array   — raw API response
```

`$payment->paymentToken` is an immutable `PaymentToken` DTO:

```php
$token = $payment->paymentToken;

$token->token;                    // string  — raw token string
$token->ttlSeconds();             // ?int    — token lifetime in seconds (timezone-independent)
$token->expiresAt();              // Carbon  — effective expiry in the application clock
$token->isExpired();              // bool    — true if already expired
$token->isExpired(60);            // bool    — true if expiring within 60s (leeway before redirect)
$token->secondsUntilExpiry();     // int     — seconds left (negative when expired)
$token->createdAt();              // Carbon  — raw gateway creation date
$token->expiredAt();              // Carbon  — raw gateway expiration date
$token->toArray();                // array{token, created, expired}
```

#### `paymentDetailsByTransactionId(string $transactionId): TransactionResponse`
#### `paymentDetailsByOrderId(string $orderId): TransactionResponse`

Look up and verify a payment server-to-server. MonCash does **not** sign
browser callbacks or webhooks — always fetch the transaction from MonCash and
verify it with `matches()` before marking an order as paid (`matches()` also
rejects fractional `$expectedCost` values even without `strict_types=1`):

```php
$tx = $moncash->paymentDetailsByTransactionId($transactionId);

if (!$tx->matches(expectedReference: $order->reference, expectedCost: $order->amount_htg, expectedTransactionId: $transactionId)) {
    abort(422, 'Payment verification failed.');
}

$tx->transactionId();   // ?string
$tx->reference();       // ?string — your orderId
$tx->cost();            // ?int    — whole HTG (null if missing or fractional)
$tx->message();         // ?string — e.g. 'successful'
$tx->payer();           // ?string — payer's MonCash phone number
$tx->isSuccessful();    // bool    — message is 'successful' and transactionId is present
$tx->toArray();         // array
$tx->raw;               // array   — raw API response
```

> **Callback & webhook idempotency:** Because MonCash can deliver both the
> customer's browser redirect and the server webhook concurrently (or replay a
> callback), enforce a `UNIQUE` database index on the MonCash `transaction_id`
> and confirm the order inside a `DB::transaction()` with `lockForUpdate()` so
> an order is never credited twice.

#### `transfer(mixed $amount, string $receiver, string $desc = '', ?string $reference = null): TransferResponse`

Send money from the business wallet to a MonCash account. Fractional or boolean
amounts are rejected even without `declare(strict_types=1)` (including direct
`new Receiver(...)`). **Generate and persist your own unique `$reference`
(max 64 chars, no leading/trailing whitespace) in your database before calling
`transfer()`** — if omitted, a unique 32-character reference is generated
automatically and remains accessible on both `$transfer->reference()` and
`$exception->transferReference()`.

> `transfer()` is **never** retried on network timeouts or `5xx` errors (once
> the request has been sent, every `MoncashException` thrown by `transfer()`
> reports `isRetryable() === false` and exposes `$e->transferReference()`).
> Only an HTTP `401` expired OAuth token — rejected before execution —
> refreshes the token conditionally and replays once. On any failed or
> uncertain transfer, reconcile `$e->transferReference()` on MonCash before
> re-issuing a payout.

```php
$transfer = $moncash->transfer(500, '50937000000', 'Payout #42', 'PAYOUT-42');

$transfer->transactionId();  // ?string — guaranteed non-empty on return
$transfer->amount();         // ?int    — whole HTG transferred (verified against request)
$transfer->receiver();       // ?string — recipient's MonCash number (verified against request)
$transfer->reference();      // ?string — gateway reference or the reference sent with the request
$transfer->message();        // ?string — e.g. 'successful'
$transfer->isSuccessful();   // bool    — message is 'successful' and transactionId is non-empty
$transfer->toArray();        // array
$transfer->raw;              // array   — raw API response
```

#### Prefunded account operations

```php
$status = $moncash->transferStatus('PAYOUT-42');
$status->status;              // string, for example "successful"
$status->isSuccessful();      // bool

$balance = $moncash->prefundedBalance();
$balance->amount();           // ?float, MonCash may return fractional HTG

$customer = $moncash->customerStatus('50937000000');
$customer->isRegistered();    // bool
$customer->isActive();        // bool
$customer->isFullyVerified(); // bool
```

These methods use `/v1/PrefundedTransactionStatus`, `GET /v1/PrefundedBalance`,
and `/v1/CustomerStatus` respectively.

---

### Error handling

All failures throw typed exceptions inheriting from `MoncashException`:

```php
use LouCov\LaravelMonCashApi\Exceptions\AuthenticationException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashConnectionException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;

try {
    $tx = MoncashApi::paymentDetailsByOrderId('ORDER-123');
} catch (MoncashRequestException $e) {
    if ($e->isNotFound()) {
        // HTTP 404 — order has not been paid on MonCash yet.
    }

    if ($e->isRetryable()) {
        // HTTP 408 / 429 / 500 / 502 / 503 / 504 — gateway outage, retry later.
    }

    $e->statusCode(); // ?int   — HTTP status code
    $e->context();    // array  — sanitized JSON payload or HTML `body_excerpt`
} catch (AuthenticationException $e) {
    // OAuth failure (`$e->isAuthError()` for 401, `$e->isForbidden()` for 403, `$e->isRetryable()` for a 5xx outage).
} catch (MoncashConnectionException $e) {
    // DNS / TLS / timeout (`$e->isRetryable()` is true on idempotent lookups/OAuth, false once `payment()` or `transfer()` was sent).
} catch (MoncashException $e) {
    // Base catch-all (including configuration errors).
}
```

---

### Observability Events

When `moncash.events` is `true` (default), the package dispatches:

- `LouCov\LaravelMonCashApi\Events\MoncashRequestSucceeded` (`$endpoint`, `$url`, `$status`, `$durationMs`, `$sandbox`)
- `LouCov\LaravelMonCashApi\Events\MoncashRequestFailed` (`$endpoint`, `$url`, `$status`, `$durationMs`, `$sandbox`, `$exception`)
- `LouCov\LaravelMonCashApi\Events\MoncashAccessTokenIssued` (`$sandbox`, `$expiresIn`, `$cachedForSeconds`)

Credentials and access tokens are **never** included in events or exception
contexts, cached OAuth tokens are **AEAD-encrypted** at rest (and in native
Laravel `CacheHit` / `KeyWritten` events), and listener exceptions are isolated
so they never mask the outcome of a payment or transfer. If your application
uses **Laravel Telescope** with `HttpClientWatcher` enabled, keep
`Telescope::hideRequestHeaders(['authorization'])` and OAuth response-body
filtering enabled in `TelescopeServiceProvider`.

---

### Testing (`MoncashApi::fake()`)

Replace both the `MoncashApi` facade and the `MoncashGateway` container binding
with an in-memory fake:

```php
use LouCov\LaravelMonCashApi\Facades\MoncashApi;
use LouCov\LaravelMonCashApi\Testing\MoncashFake;

$fake = MoncashApi::fake();

$fake->fakeTransactionByOrderId(
    'ORDER-123',
    MoncashFake::transactionResponse(reference: 'ORDER-123', cost: 1000, transactionId: 'TXN-999'),
);

// Exercise your application code...

$fake->assertPaymentCreatedFor(1000, 'ORDER-123');
$fake->assertOrderLookedUp('ORDER-123');
```

For prefunded operations, `fakeTransferStatus($reference, $response)`,
`fakeBalance($response)` and `fakeCustomerStatus($account, $response)` accept a
response object (see `MoncashFake::transferStatusResponse()`,
`MoncashFake::prefundedBalanceResponse()` and
`MoncashFake::customerStatusResponse()`), an exception or a closure. Customer
phone numbers are matched in normalized form (`37000000`, `50937000000`,
`+509 3700-0000`). An unstubbed transfer reference raises a 404 exception.
Check recorded calls with `assertTransferStatusChecked($reference)`,
`assertPrefundedBalanceChecked()` and `assertCustomerStatusChecked($account)`.


## Running Package Checks & Tests

```bash
composer check     # composer audit + PHPStan (level 8) + PHPUnit
composer analyse   # PHPStan static analysis only
composer test      # PHPUnit test suite only
```


## Security

Please review our [Security Policy](SECURITY.md) for supported versions and how
to report a vulnerability privately (via GitHub Private Vulnerability Reporting
or by emailing covilloocko@gmail.com — never via public issues).


## Credits

- [Louco COVIL](http://www.linkedin.com/in/loucov)


## License

MIT. See [LICENSE](LICENSE).
