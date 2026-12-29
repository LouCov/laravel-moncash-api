# Changelog

## v4.0.0

### Added
- Transfer status lookup, prefunded balance lookup, and MonCash customer status lookup (including Digicel's documented `fullykc` KYC type variant).
- Legacy v3 config detection that blocks ambiguous live mode (including pre-upgrade config caches without explicit system confirmation) until operators review their sandbox setting.
- Strict MonCash payment-token date parsing, `gateway_timezone` validation, HTTPS enforcement for gateway base URLs, live container configuration resolution, and improved `.env` installer failure reporting.
- Prefunded call recording, response factories (`transferStatusResponse()`, `prefundedBalanceResponse()`, `customerStatusResponse()`), normalized phone matching, closure/exception scripting, and `404` unknown-transfer handling in `MoncashFake`.

### Changed
- `MoncashGateway` now uses `mixed` amounts and includes prefunded endpoints. Custom implementations must adopt the v4 contract.
- Supported runtime is PHP 8.2+ and Laravel 12–13. Laravel 9–11 are no longer in the support matrix.
- Cached OAuth tokens are now AEAD-encrypted at rest and in native Laravel cache events (`KeyWritten`, `CacheHit`), cache keys isolate by environment, API base URL, and client ID, cache backend exception messages omit backend details, and `moncash:health` probes OAuth via `probeAccessToken()` without evicting the shared production token cache.
- OAuth renewal lock budget now includes retry delays. A second 401 conditionally evicts its rejected token without a third replay.
- `#[SensitiveParameter]` now protects HTTP `Response` objects and raw gateway/request payloads across validation paths; `ResponseContext` redacts compact keys (`accesstoken`), prefixed keys (`MONCASH_SECRET_KEY`), quoted secrets containing spaces (even on truncated payloads), and phone numbers in free-text diagnostics, while malformed OAuth 200 responses omit raw body excerpts.
- Gateway responses with contradictory `status`/`mode` fields, incomplete `RetrievePayment` payloads, invalid or associative `CustomerStatus` entries, non-finite prefunded balances, or malformed transfer receiver phone strings are rejected; `paths.redirect` is verified to end with `?token=` / `&token=` before creating a session; whitespace-only OAuth credentials are rejected and `PaymentToken` trims token strings consistently.
- `EnvFileSynchronizer` respects `$app->environmentFilePath()` (e.g. `.env.testing`) and aligns with `vlucas/phpdotenv` (quoted variable names, only `"`/`'` multiline delimiters, safe abort on unterminated quoted strings), `ComposerJsonEditor` preserves empty JSON objects (`{}`), and `MoncashFake` clones and enriches simulated `transfer()`/`payment()` exceptions per call without mutating shared stub instances.

### Migration from v3
- Update custom `MoncashGateway` implementations to the v4 signatures and new methods, or use `MoncashApi::fake()` in tests.
- On an existing app, inspect `MONCASH_SANDBOX` and the published `config/moncash.php`. A blank value from a v3.3.0 config is treated as ambiguous and blocked. Set it explicitly to `true` or `false`, publish the v4 config, clear the config cache, then run `php artisan moncash:health`.
- New read APIs are `transferStatus($reference)`, `prefundedBalance()`, and `customerStatus($account)`.

## v3.3.1

### Fixed
- **Standalone `config/moncash.php`:** boolean flags (including blank `MONCASH_SANDBOX=`) are parsed in pure PHP with no dependency on package classes, so a published config kept after `composer remove` never breaks Laravel boot.
- **Transfer `reference`, strict response checks & non-retryable writes:** `Receiver` and `MoncashApi::transfer()` send a unique `reference` (max 64 chars, auto-generated when omitted); `TransferService::send()` requires matching `amount`, normalized Haitian/international `receiver` (preserving non-Haitian prefixes), and matching `reference` when returned; URL resolution runs inside `try` so `$e->transferReference()` is always preserved; failures raised after sending a non-idempotent request (`create_payment` or `transfer`) report `isRetryable() === false`.
- **Isolated events, strict HTTP 200 validation & preserved HTTP status:** listener exceptions are caught so observability bugs never mask completed payments or transfers; `PaymentService::create()` requires a non-empty string `payment_token.token`, valid `created`/`expired` dates with positive lifetime (`ttlSeconds() > 0`), and anchors `receivedAt` when the response arrives; `TransactionService` rejects empty/malformed `{}` responses and verifies the returned `transaction_id`/`reference` matches the one requested before emitting `MoncashRequestSucceeded`; validation exceptions preserve the gateway HTTP status (`200`/`202`).
- **HTTP `401` vs `403` classification:** `MoncashException::isAuthError()` now matches `401` only, and `isForbidden()` covers `403` (which MonCash also uses for business limits such as Maximum Account Balance on transfers).
- **No silent float/boolean coercion or integer overflow:** `Order`, `Receiver`, `payment()`, `transfer()`, and `TransactionResponse::matches()` validate `mixed` amounts via `Guard::wholeAmount()` before PHP can coerce floats (`150.99 → 150`) or booleans (`true → 1`), and reject values overflowing `PHP_INT_MIN..PHP_INT_MAX`; `Receiver` rejects leading/trailing whitespace in `reference`.
- **Empty `transaction_id` rejected:** `TransactionResponse::transactionId()`, `reference()`, `message()`, and `payer()` trim and return `null` on empty/whitespace values; `isSuccessful()` and `matches()` reject empty `transaction_id`.
- **DST-safe `PaymentToken::ttlSeconds()`:** `created` and `expired` timestamps are parsed in `UTC` when computing token lifetime, preventing ±3 600 s jumps across Daylight Saving Time transitions.
- **Hardened redaction, cache error wrapping & locked `401` refresh:** `ResponseContext` redacts `payment_token`, normalizes camelCase/kebab-case keys (`accessToken`, `client-secret`, `business_key`, `client_id`), scrubs JSON-quoted and bare `key=value` / `Bearer` / `Basic` / JWT secrets, masks phone numbers, and detaches raw Guzzle exceptions; `#[SensitiveParameter]` shields bearer tokens in traces on PHP 8.2+ (including `writeCachedToken()`); `Authentication` wraps cache backend failures in `AuthenticationException`, checks `Cache::put()` return value so `cachedForSeconds` is accurate, uses `refreshAccessTokenIfMatches()` under the renewal lock so a rejected token is never replayed even on lock timeout, dispatches `MoncashAccessTokenIssued` even with caching disabled, and holds the OAuth lock across the full HTTP retry budget.
- **Symlink-safe, `export`-aware `.env` sync & non-destructive uninstall:** `EnvFileSynchronizer` recognizes `export KEY=...` declarations, skips read-only target files (`is_writable`), resolves symlinks (`realpath`), and locks a dedicated temp lockfile so atomic renames remain serialized across processes; `MoncashServiceProvider` and `ComposerScripts` no longer delete `config/moncash.php` or `.env` on `composer remove`.

## v3.3.0

### Added
- Native OAuth2 access-token cache respecting MonCash's short-lived `expires_in` (`~59s` minus `ttl_buffer`, anti-stampede lock, automatic invalidation and single retry on `401`).
- `MoncashGateway` contract and `MoncashApi::fake()` (`MoncashFake`) with response factories and PHPUnit assertions.
- `php artisan moncash:health` (`--json`) command to diagnose credentials and gateway availability.
- Observability events: `MoncashRequestSucceeded`, `MoncashRequestFailed`, `MoncashAccessTokenIssued`.
- `MoncashException` classification helpers (`statusCode()`, `isRetryable()`, `isNotFound()`, `isAuthError()`, `isClientError()`) and `ResponseContext` sanitizer (secret redaction + tag-free `body_excerpt` for non-JSON HTML error responses).
- Timezone-independent `PaymentToken::ttlSeconds()`, `expiresAt()`, and `isExpired(int $leewaySeconds = 0)`.
- `TransactionResponse::isSuccessful()`, `TransactionResponse::matches()`, strict whole-HTG amount parsing (`Guard::wholeAmount()`), `Order::fromAmount()`, and identifier validation (`Guard::identifier()`).
- Optional `forbid_sandbox_in_production` guard and `http.connect_timeout` configuration.

### Changed / Fixed
- `MONCASH_SANDBOX` and boolean flags are parsed with `FILTER_VALIDATE_BOOL` so `"false"` / `"0"` never evaluate to `true`.
- HTTP retries now only apply to transient errors (`ConnectionException`, `408`, `429`, `500`, `502`, `503`, `504`) on idempotent endpoints (`oauth`, `retrieve_transaction`, `retrieve_order`); `create_payment` and `transfer` are never retried automatically.
- `TransactionResponse::cost()` and `TransferResponse::amount()` no longer truncate fractional values via `(int)`.
