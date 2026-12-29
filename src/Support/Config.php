<?php

namespace LouCov\LaravelMonCashApi\Support;

use LouCov\LaravelMonCashApi\Exceptions\MoncashException;

/**
 * Typed access to the package configuration.
 *
 * Wraps the `config/moncash.php` array so callers don't have to deal with
 * bare array keys or repeatedly call `config()`.
 */
final class Config
{
    /**
     * Endpoints that can safely be retried: they do not create anything on
     * the gateway side.
     */
    private const IDEMPOTENT_PATHS = ['oauth', 'retrieve_transaction', 'retrieve_order', 'transfer_status', 'prefunded_balance', 'customer_status'];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly ?string $appEnvironment = null,
    ) {
    }

    public function isSandbox(): bool
    {
        return self::toBool($this->config['sandbox'] ?? true, true);
    }

    public function environmentName(): string
    {
        return $this->isSandbox() ? 'sandbox' : 'live';
    }

    public function needsSandboxMigration(): bool
    {
        return !$this->isSandbox() && ($this->config['legacy_sandbox'] ?? false) === true;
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
            self::toBool($this->config['forbid_sandbox_in_production'] ?? false, false)
            && $this->appEnvironment === 'production'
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
        $value = data_get($this->config, 'credentials.business_key');

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function apiBaseUrl(): string
    {
        return rtrim($this->requireString('endpoints.' . $this->environmentName() . '.api'), '/');
    }

    public function redirectBaseUrl(): string
    {
        return rtrim($this->requireString('endpoints.' . $this->environmentName() . '.redirect'), '/');
    }

    public function redirectPrefix(): string
    {
        $base = $this->redirectBaseUrl();
        $path = $this->path('redirect');

        if (!str_starts_with($base, 'https://') || !str_starts_with($path, '/')
            || filter_var($base . $path, FILTER_VALIDATE_URL) === false) {
            throw new MoncashException('Invalid MonCash payment redirect configuration.');
        }

        return $base . $path;
    }

    public function path(string $name): string
    {
        return $this->requireString("paths.$name");
    }

    public function isIdempotent(string $pathKey): bool
    {
        return in_array($pathKey, self::IDEMPOTENT_PATHS, true);
    }

    public function httpConnectTimeout(): int
    {
        return max(1, (int) data_get($this->config, 'http.connect_timeout', 5));
    }

    public function httpTimeout(): int
    {
        return max(1, (int) data_get($this->config, 'http.timeout', 15));
    }

    /**
     * Number of additional attempts after a transient failure.
     */
    public function httpRetries(): int
    {
        return max(0, (int) data_get($this->config, 'http.retries', 2));
    }

    public function httpRetryWait(): int
    {
        return max(0, (int) data_get($this->config, 'http.retry_wait', 200));
    }

    public function tokenCacheEnabled(): bool
    {
        return self::toBool(data_get($this->config, 'token_cache.enabled', true), true);
    }

    public function tokenCacheStore(): ?string
    {
        $store = data_get($this->config, 'token_cache.store');

        return is_string($store) && $store !== '' ? $store : null;
    }

    public function tokenCacheTtlBuffer(): int
    {
        return max(0, (int) data_get($this->config, 'token_cache.ttl_buffer', 10));
    }

    public function tokenCacheLockSeconds(): int
    {
        return max(1, (int) data_get($this->config, 'token_cache.lock_seconds', 10));
    }

    /**
     * Cache key isolated per environment and client id. The client id is
     * hashed so it never appears in clear text in the cache backend.
     */
    public function tokenCacheKey(): string
    {
        $prefix = (string) data_get($this->config, 'token_cache.prefix', 'moncash:oauth_token');

        return $prefix . ':' . hash('sha256', $this->environmentName() . '|' . $this->clientId());
    }

    public function gatewayTimezone(): ?string
    {
        $tz = $this->config['gateway_timezone'] ?? null;

        return is_string($tz) && $tz !== '' ? $tz : null;
    }

    public function eventsEnabled(): bool
    {
        return self::toBool($this->config['events'] ?? true, true);
    }

    private function requireString(string $key, ?string $envHint = null): string
    {
        $value = data_get($this->config, $key);

        if (!is_string($value) || $value === '') {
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
