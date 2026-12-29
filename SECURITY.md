# Security Policy

## Supported Versions

Only the latest major release line receives security updates:

| Version | Supported |
|---|---|
| `3.x` | Yes |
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

- **No secret leakage:** OAuth credentials and bearer tokens are never included
  in dispatched events, and sensitive keys (`access_token`, `secret_key`,
  `token`, etc.) are redacted from exception contexts.
- **Safe retry semantics:** non-idempotent money operations (`CreatePayment`,
  `Transfert`) are never retried automatically, preventing duplicate sessions
  or double payouts on network timeouts.
- **Server-side verification:** MonCash callbacks and webhooks are unsigned;
  always re-fetch transaction details from the gateway and validate them with
  `TransactionResponse::matches()` before fulfilling an order.
- **Automated scanning:** every change is checked with `composer audit`,
  PHPStan static analysis, Dependabot alerts, and GitHub Dependency Review.
