<?php

namespace LouCov\LaravelMonCashApi;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use LouCov\LaravelMonCashApi\Events\MoncashAccessTokenIssued;
use LouCov\LaravelMonCashApi\Events\MoncashRequestFailed;
use LouCov\LaravelMonCashApi\Events\MoncashRequestSucceeded;
use LouCov\LaravelMonCashApi\Exceptions\AuthenticationException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashConnectionException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashException;
use LouCov\LaravelMonCashApi\Http\RequestBuilder;
use LouCov\LaravelMonCashApi\Support\Config;
use LouCov\LaravelMonCashApi\Support\ResponseContext;
use Throwable;

/**
 * Handles the OAuth client-credentials flow against the MonCash gateway.
 *
 * MonCash access tokens live ~59 seconds. When the token cache is enabled
 * the token is cached for `expires_in - ttl_buffer` seconds, shared across
 * requests and protected by an anti-stampede lock. Cache backend failures
 * are wrapped in `AuthenticationException`, and concurrent `401` responses
 * use `refreshAccessTokenIfMatches()` so a rejected token is never replayed
 * and a freshly issued token is never evicted.
 */
class Authentication
{
    public function __construct(
        private readonly Config $config,
        private readonly HttpFactory $http,
        private readonly ?CacheFactory $cache = null,
        private readonly ?Dispatcher $events = null,
    ) {
    }

    /**
     * Return a valid OAuth access token (from cache when possible).
     */
    public function getAccessToken(): string
    {
        $this->config->assertEnvironmentIsAllowed();

        $store = $this->cacheStore();
        if ($store === null) {
            return $this->issueWithoutCaching();
        }

        $key = $this->config->tokenCacheKey();

        $cached = $this->readCachedToken($store, $key);
        if ($cached !== null) {
            return $cached;
        }

        $lockProvider = $store->getStore();

        if (!$lockProvider instanceof LockProvider) {
            return $this->issueAndCache($store, $key);
        }

        $waitSeconds = $this->config->tokenCacheLockSeconds();
        $holdSeconds = $this->lockHoldSeconds();

        try {
            return $lockProvider->lock($key . ':lock', $holdSeconds)->block($waitSeconds, function () use ($store, $key): string {
                // Another worker may have refreshed the token while we waited.
                $cached = $this->readCachedToken($store, $key);

                return $cached !== null
                    ? $cached
                    : $this->issueAndCache($store, $key);
            });
        } catch (LockTimeoutException) {
            $cached = $this->readCachedToken($store, $key);

            return $cached !== null
                ? $cached
                : $this->issueWithoutCaching();
        } catch (MoncashException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AuthenticationException(
                'MonCash token cache lock error: ' . ResponseContext::sanitizeText($e->getMessage()),
            );
        }
    }

    /**
     * Discard the cached token and fetch a brand new one.
     */
    public function refreshAccessToken(): string
    {
        $this->forgetAccessToken();

        return $this->getAccessToken();
    }

    /**
     * Ensure a token different from `$rejectedToken` is returned after a
     * `401` response:
     * - if another worker already stored a newer token, reuse it;
     * - if the cache still holds `$rejectedToken` (or is empty), refresh under
     *   the renewal lock;
     * - if the lock times out and `$rejectedToken` is still cached, fetch a
     *   fresh token directly without replaying `$rejectedToken` or writing
     *   outside the lock.
     */
    public function refreshAccessTokenIfMatches(#[\SensitiveParameter] string $rejectedToken): string
    {
        $this->config->assertEnvironmentIsAllowed();

        $store = $this->cacheStore();
        if ($store === null) {
            return $this->issueWithoutCaching();
        }

        $key = $this->config->tokenCacheKey();
        $refresh = function () use ($store, $key, $rejectedToken): string {
            $cached = $this->readCachedToken($store, $key);

            if ($cached !== null && $cached !== $rejectedToken) {
                return $cached;
            }

            if ($cached === $rejectedToken) {
                try {
                    $store->forget($key);
                } catch (Throwable $e) {
                    throw new AuthenticationException(
                        'Unable to clear cached MonCash access token: ' . ResponseContext::sanitizeText($e->getMessage()),
                    );
                }
            }

            return $this->issueAndCache($store, $key);
        };

        $lockProvider = $store->getStore();
        if (!$lockProvider instanceof LockProvider) {
            return $refresh();
        }

        $waitSeconds = $this->config->tokenCacheLockSeconds();

        try {
            return $lockProvider->lock($key . ':lock', $this->lockHoldSeconds())->block($waitSeconds, $refresh);
        } catch (LockTimeoutException) {
            $cached = $this->readCachedToken($store, $key);

            if ($cached !== null && $cached !== $rejectedToken) {
                return $cached;
            }

            return $this->issueWithoutCaching();
        } catch (MoncashException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AuthenticationException(
                'MonCash token cache lock error: ' . ResponseContext::sanitizeText($e->getMessage()),
            );
        }
    }

    /**
     * Discard the cached token (no-op when the cache is disabled).
     */
    public function forgetAccessToken(): void
    {
        $store = $this->cacheStore();
        if ($store === null) {
            return;
        }

        try {
            $store->forget($this->config->tokenCacheKey());
        } catch (Throwable $e) {
            throw new AuthenticationException(
                'Unable to clear cached MonCash access token: ' . ResponseContext::sanitizeText($e->getMessage()),
            );
        }
    }

    /**
     * Discard the cached token only when it still matches the rejected token,
     * under the same lock used for token renewal so a concurrent `401` cannot
     * evict a freshly refreshed token.
     */
    public function forgetAccessTokenIfMatches(#[\SensitiveParameter] string $rejectedToken): void
    {
        $store = $this->cacheStore();
        if ($store === null) {
            return;
        }

        $key = $this->config->tokenCacheKey();
        $evict = function () use ($store, $key, $rejectedToken): void {
            if ($this->readCachedToken($store, $key) === $rejectedToken) {
                try {
                    $store->forget($key);
                } catch (Throwable $e) {
                    throw new AuthenticationException(
                        'Unable to clear cached MonCash access token: ' . ResponseContext::sanitizeText($e->getMessage()),
                    );
                }
            }
        };

        $lockProvider = $store->getStore();
        if (!$lockProvider instanceof LockProvider) {
            $evict();

            return;
        }

        $waitSeconds = $this->config->tokenCacheLockSeconds();

        try {
            $lockProvider->lock($key . ':lock', $this->lockHoldSeconds())->block($waitSeconds, $evict);
        } catch (LockTimeoutException) {
            // Another worker currently holds the lock (likely refreshing the token);
            // skip eviction so we cannot wipe a newly issued token outside the lock.
        } catch (MoncashException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AuthenticationException(
                'MonCash token cache lock error: ' . ResponseContext::sanitizeText($e->getMessage()),
            );
        }
    }

    private function lockHoldSeconds(): int
    {
        $waitSeconds = $this->config->tokenCacheLockSeconds();
        $attemptBudget = ($this->config->httpConnectTimeout() + $this->config->httpTimeout())
            * ($this->config->httpRetries() + 1);

        return max($waitSeconds, $attemptBudget + 2);
    }

    private function issueWithoutCaching(): string
    {
        [$token, $expiresIn] = $this->requestNewToken();
        $this->dispatch(new MoncashAccessTokenIssued($this->config->isSandbox(), $expiresIn, 0));

        return $token;
    }

    private function issueAndCache(CacheRepository $store, string $key): string
    {
        [$token, $expiresIn] = $this->requestNewToken();

        $ttl = $expiresIn - $this->config->tokenCacheTtlBuffer();
        $cachedFor = 0;

        if ($ttl > 0 && $this->writeCachedToken($store, $key, $token, $ttl)) {
            $cachedFor = $ttl;
        }

        $this->dispatch(new MoncashAccessTokenIssued($this->config->isSandbox(), $expiresIn, $cachedFor));

        return $token;
    }

    /**
     * @return array{0: string, 1: int} [token, expiresInSeconds]
     */
    private function requestNewToken(): array
    {
        $endpoint = '';
        $startedAt = hrtime(true);

        try {
            $endpoint = $this->config->apiBaseUrl() . $this->config->path('oauth');
            $response = $this->send($endpoint);

            if (!$response->successful()) {
                throw new AuthenticationException(
                    'MonCash authentication failed with HTTP status ' . $response->status(),
                    code: $response->status(),
                    context: ResponseContext::fromResponse($response),
                );
            }

            $payload = json_decode($response->body(), true);
            $token = is_array($payload) ? ($payload['access_token'] ?? null) : null;

            if (!is_string($token) || trim($token) === '') {
                throw new AuthenticationException(
                    'MonCash authentication response did not contain an access_token.',
                    code: $response->status(),
                    context: ResponseContext::fromResponse($response),
                );
            }

            $expiresIn = (int) ($payload['expires_in'] ?? 0);
        } catch (MoncashException $e) {
            $this->dispatch(new MoncashRequestFailed(
                'oauth', $endpoint, $e->statusCode(), self::elapsedMs($startedAt), $this->config->isSandbox(), $e,
            ));

            throw $e;
        }

        $this->dispatch(new MoncashRequestSucceeded(
            'oauth', $endpoint, $response->status(), self::elapsedMs($startedAt), $this->config->isSandbox(),
        ));

        return [$token, max(0, $expiresIn)];
    }

    private function send(string $endpoint): Response
    {
        try {
            return RequestBuilder::for($this->http, $this->config, 'oauth')
                ->withBasicAuth($this->config->clientId(), $this->config->secretKey())
                ->asForm()
                ->post($endpoint, [
                    'scope'      => 'read,write',
                    'grant_type' => 'client_credentials',
                ]);
        } catch (MoncashException $e) {
            throw $e;
        } catch (ConnectionException $e) {
            // Do not attach the underlying Guzzle exception as `$previous`,
            // as its stack trace / request instance may retain Basic Auth headers.
            throw new MoncashConnectionException(
                'Unable to reach MonCash authentication endpoint: ' . ResponseContext::sanitizeText($e->getMessage()),
                retryable: true,
            );
        } catch (Throwable $e) {
            throw new AuthenticationException(
                'Unexpected error while authenticating with MonCash: ' . ResponseContext::sanitizeText($e->getMessage()),
            );
        }
    }

    private function cacheStore(): ?CacheRepository
    {
        if ($this->cache === null || !$this->config->tokenCacheEnabled()) {
            return null;
        }

        try {
            return $this->cache->store($this->config->tokenCacheStore());
        } catch (Throwable $e) {
            throw new AuthenticationException(
                'Unable to access MonCash token cache store: ' . ResponseContext::sanitizeText($e->getMessage()),
            );
        }
    }

    private function readCachedToken(CacheRepository $store, string $key): ?string
    {
        try {
            $cached = $store->get($key);
        } catch (Throwable $e) {
            throw new AuthenticationException(
                'Unable to read cached MonCash access token: ' . ResponseContext::sanitizeText($e->getMessage()),
            );
        }

        return is_string($cached) && $cached !== '' ? $cached : null;
    }

    private function writeCachedToken(
        CacheRepository $store,
        string $key,
        #[\SensitiveParameter] string $token,
        int $ttl,
    ): bool {
        try {
            return $store->put($key, $token, $ttl) === true;
        } catch (Throwable $e) {
            throw new AuthenticationException(
                'Unable to store MonCash access token in cache: ' . ResponseContext::sanitizeText($e->getMessage()),
            );
        }
    }

    private function dispatch(object $event): void
    {
        if ($this->events === null || !$this->config->eventsEnabled()) {
            return;
        }

        try {
            $this->events->dispatch($event);
        } catch (Throwable) {
            // Observability listener failures must never break authentication.
        }
    }

    private static function elapsedMs(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
