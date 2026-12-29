# Changelog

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
