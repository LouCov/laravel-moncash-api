# Security Policy

## Supported Versions

Only the latest major release line receives security updates:

| Version | Supported |
|---|---|
| `4.x` | Yes |
| `3.x` | No |
| `< 3.0` | No |

## Reporting a Vulnerability

Please **do not** report security vulnerabilities through public GitHub issues,
discussions, or pull requests.

Use one of the following private channels instead:

1. **GitHub Private Vulnerability Reporting (preferred):**
   [Open a private security advisory](https://github.com/LouCov/laravel-moncash-api/security/advisories/new)
2. **Email:** [covilloocko@gmail.com](mailto:covilloocko@gmail.com)

### What to include

- Affected package version(s), PHP version, and Laravel version
- A clear description of the vulnerability and its potential impact
- Minimal reproduction steps or proof-of-concept code
- Any suggested mitigation if you already have one

### Response timeline

- **Acknowledgement:** within **48 hours**
- **Initial triage & severity assessment:** within **5 business days**
- **Fix & coordinated disclosure:** as soon as a patch is verified; credit is
  given in the release notes unless you prefer to remain anonymous

## Security Practices in This Package

- **Diagnostic redaction & encrypted OAuth cache:** OAuth credentials and bearer
  tokens are never included in dispatched package events, and cached OAuth
  tokens are AEAD-encrypted (`sodium_crypto_secretbox` / `aes-256-gcm` keyed
  from `MONCASH_SECRET_KEY` and bound to the cache key) so plaintext bearer
  tokens never appear at rest in Redis/DB or in native Laravel cache events
  (`WritingKey`, `KeyWritten`, `CacheHit` / Laravel Telescope `CacheWatcher`).
  If your application runs **Laravel Telescope** with `HttpClientWatcher`
  enabled, ensure `Telescope::hideRequestHeaders(['authorization'])` and
  response-token filtering remain active in `TelescopeServiceProvider`.
  `#[SensitiveParameter]` hides bearer tokens, HTTP `Response` objects, and raw
  payloads from exception stack traces on **PHP 8.2+**; transport exceptions are
  detached from raw Guzzle request objects; sensitive keys (`access_token`,
  `accessToken`, `accesstoken`, `MONCASH_SECRET_KEY`, `payment_token`,
  `client-secret`, `client_id`, `secret_key`, `business_key`, `token`, etc.),
  inline `Bearer`/`Basic`/JWT strings, JSON-quoted secrets (including values
  with spaces), and `key=value` pairs are redacted; phone numbers in structured
  fields and recognizable phone numbers in free text are partially masked. Treat
  diagnostic logs as sensitive.
- **Gateway configuration:** API and redirect base URLs require HTTPS. An
  unversioned cache selecting live mode requires explicit confirmation from
  the system environment. Responses with contradictory mode or status fields
  are rejected before emitting a success event.
- **Safe retry semantics:** network errors, timeouts, `429`, and `5xx`
  responses are **never** retried on `CreatePayment` or `Transfert`; once a
  non-idempotent request has been sent, every failure reports
  `isRetryable() === false`, and transfer errors always expose
  `$e->transferReference()` for manual reconciliation (even when endpoint
  configuration is missing or OAuth fails before sending). Only an HTTP
  `401 Unauthorized` (expired/revoked OAuth token rejected before gateway
  execution, per RFC 9110 §15.5.2) triggers a conditional token eviction and
  single replay.
- **Isolated observability:** exceptions thrown inside event listeners never
  mask the result of a payment, transfer, or authentication call.
- **Server-side verification:** MonCash callbacks and webhooks are unsigned;
  always re-fetch transaction details from the gateway and validate them with
  `TransactionResponse::matches()` before fulfilling an order.
- **Automated scanning:** every change is checked with `composer audit`,
  PHPStan static analysis, Dependabot alerts, and GitHub Dependency Review.
