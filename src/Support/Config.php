<?php

namespace LouCov\LaravelMonCashApi\Support;

use Closure;
use LouCov\LaravelMonCashApi\Exceptions\MoncashException;

/**
 * Typed access to the package configuration.
 *
 * Wraps the `config/moncash.php` array (or a live container resolver) so
 * callers don't have to deal with bare array keys or stale snapshots.
 */
final class Config
{
    /**
     * Endpoints that can safely be retried: they do not create anything on
     * the gateway side.
     */
    private const IDEMPOTENT_PATHS = ['oauth', 'retrieve_transaction', 'retrieve_order', 'transfer_status', 'prefunded_balance', 'customer_status'];

    /** @var array<string, mixed>|Closure(): array<string, mixed> */
    private readonly array|Closure $config;

    /** @var string|Closure(): (?string)|null */
    private readonly string|Closure|null $appEnvironment;

    /**
     * @param array<string, mixed>|Closure(): array<string, mixed> $config
     * @param string|Closure(): (?string)|null                     $appEnvironment
     */
    public function __construct(
        array|Closure $config,
        string|Closure|null $appEnvironment = null,
    ) {
        $this->config = $config;
        $this->appEnvironment = $appEnvironment;
    }

    /**
     * @return array<string, mixed>
     */
    private function raw(): array
    {
        return is_array($this->config) ? $this->config : ($this->config)();
    }

    private function environment(): ?string
    {
        return $this->appEnvironment instanceof Closure
            ? ($this->appEnvironment)()
            : $this->appEnvironment;
    }

    public function isSandbox(): bool
    {
        return self::toBool($this->raw()['sandbox'] ?? true, true);
    }

    public function environmentName(): string
    {
        return $this->isSandbox() ? 'sandbox' : 'live';
    }

    public function needsSandboxMigration(): bool
    {
        return !$this->isSandbox() && ($this->raw()['legacy_sandbox'] ?? false) === true;
    }

    /**
     * Throw when sandbox mode is used in production while the guard is on.
     */
    public function assertEnvironmentIsAllowed(): void
    {
        if ($this->needsSandboxMigration()) {
            throw new MoncashException(
                'Ambiguous live mode in legacy MonCash config. Review MONCASH_SANDBOX, migrate config/moncash.php and rebuild the configuration cache.'
            );
        }

        if (
            self::toBool($this->raw()['forbid_sandbox_in_production'] ?? false, false)
            && $this->environment() === 'production'
            && $this->isSandbox()
        ) {
            throw new MoncashException(
                'MonCash sandbox mode is forbidden in production (set MONCASH_SANDBOX=false).'
            );
        }
    }

    public function clientId(): string
    {
        return $this->requireString('credentials.client_id', 'MONCASH_CLIENT_ID');
    }

    public function secretKey(): string
    {
        return $this->requireString('credentials.secret_key', 'MONCASH_SECRET_KEY');
    }

    public function businessKey(): ?string
    {
        $value = data_get($this->raw(), 'credentials.business_key');

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function apiBaseUrl(): string
    {
        return $this->baseUrl('api');
    }

    public function redirectBaseUrl(): string
    {
        return $this->baseUrl('redirect');
    }

    private function baseUrl(string $type): string
    {
        $url = rtrim($this->requireString('endpoints.' . $this->environmentName() . '.' . $type), '/');
        $parts = parse_url($url);

        if (filter_var($url, FILTER_VALIDATE_URL) === false
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            throw new MoncashException("Invalid MonCash $type base URL. Use HTTPS with a valid host and no credentials, query or fragment.");
        }

        return $url;
    }

    public function redirectPrefix(): string
    {
        $base = $this->redirectBaseUrl();
        $path = $this->path('redirect');
        $full = $base . $path;

        if (
            filter_var($full, FILTER_VALIDATE_URL) === false
            || str_contains($path, '#')
            || preg_match('/\?(?:[^#]*&)?token=$/', $path) !== 1
        ) {
            throw new MoncashException('Invalid MonCash payment redirect configuration: `paths.redirect` must end with `?token=` (or `&token=`).');
        }

        return $full;
    }

    public function path(string $name): string
    {
        $path = $this->requireString("paths.$name");
        if (!str_starts_with($path, '/')) {
            throw new MoncashException("MonCash path `$name` must start with a slash.");
        }

        return $path;
    }

    public function isIdempotent(string $pathKey): bool
    {
        return in_array($pathKey, self::IDEMPOTENT_PATHS, true);
    }

    public function httpConnectTimeout(): int
    {
        return max(1, (int) data_get($this->raw(), 'http.connect_timeout', 5));
    }

    public function httpTimeout(): int
    {
        return max(1, (int) data_get($this->raw(), 'http.timeout', 15));
    }

    /**
     * Number of additional attempts after a transient failure.
     */
    public function httpRetries(): int
    {
        return max(0, (int) data_get($this->raw(), 'http.retries', 2));
    }

    public function httpRetryWait(): int
    {
        return max(0, (int) data_get($this->raw(), 'http.retry_wait', 200));
    }

    public function tokenCacheEnabled(): bool
    {
        return self::toBool(data_get($this->raw(), 'token_cache.enabled', true), true);
    }

    public function tokenCacheStore(): ?string
    {
        $store = data_get($this->raw(), 'token_cache.store');

        return is_string($store) && $store !== '' ? $store : null;
    }

    public function tokenCacheTtlBuffer(): int
    {
        return max(0, (int) data_get($this->raw(), 'token_cache.ttl_buffer', 10));
    }

    public function tokenCacheLockSeconds(): int
    {
        return max(1, (int) data_get($this->raw(), 'token_cache.lock_seconds', 10));
    }

    /**
     * Cache key isolated per environment, API base URL and client id. The
     * fingerprint is hashed so credentials never appear in clear text in the
     * cache backend.
     */
    public function tokenCacheKey(): string
    {
        $prefix = (string) data_get($this->raw(), 'token_cache.prefix', 'moncash:oauth_token');

        return $prefix . ':' . hash('sha256', $this->environmentName() . '|' . $this->apiBaseUrl() . '|' . $this->clientId());
    }

    public function gatewayTimezone(): ?string
    {
        $tz = $this->raw()['gateway_timezone'] ?? null;

        if ($tz === null || (is_string($tz) && trim($tz) === '')) {
            return null;
        }

        if (!is_string($tz) || @timezone_open(trim($tz)) === false) {
            throw new MoncashException('Invalid MonCash `gateway_timezone` configuration (check MONCASH_GATEWAY_TIMEZONE).');
        }

        return trim($tz);
    }

    public function eventsEnabled(): bool
    {
        return self::toBool($this->raw()['events'] ?? true, true);
    }

    private function requireString(string $key, ?string $envHint = null): string
    {
        $value = data_get($this->raw(), $key);

        if (!is_string($value) || trim($value) === '') {
            $hint = $envHint ? " (check the $envHint environment variable)" : '';
            throw new MoncashException("Missing MonCash config value for `$key`.$hint");
        }

        return $value;
    }

    public static function toBool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
