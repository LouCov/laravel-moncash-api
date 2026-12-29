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
 * requests and protected by an anti-stampede lock. MoncashClient calls
 * forgetAccessToken() when the gateway answers `401`.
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
            return $this->requestNewToken()[0];
        }

        $key = $this->config->tokenCacheKey();

        $cached = $store->get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $lockProvider = $store->getStore();

        if (!$lockProvider instanceof LockProvider) {
            return $this->issueAndCache($store, $key);
        }

        $seconds = $this->config->tokenCacheLockSeconds();

        try {
            return $lockProvider->lock($key . ':lock', $seconds)->block($seconds, function () use ($store, $key): string {
                // Another worker may have refreshed the token while we waited.
                $cached = $store->get($key);

                return is_string($cached) && $cached !== ''
                    ? $cached
                    : $this->issueAndCache($store, $key);
            });
        } catch (LockTimeoutException) {
            return $this->issueAndCache($store, $key);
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
     * Discard the cached token (no-op when the cache is disabled).
     */
    public function forgetAccessToken(): void
    {
        $this->cacheStore()?->forget($this->config->tokenCacheKey());
    }

    private function issueAndCache(CacheRepository $store, string $key): string
    {
        [$token, $expiresIn] = $this->requestNewToken();

        $ttl = $expiresIn - $this->config->tokenCacheTtlBuffer();
        if ($ttl > 0) {
            $store->put($key, $token, $ttl);
        }

        $this->dispatch(new MoncashAccessTokenIssued($this->config->isSandbox(), $expiresIn, max(0, $ttl)));

        return $token;
    }

    /**
     * @return array{0: string, 1: int} [token, expiresInSeconds]
     */
    private function requestNewToken(): array
    {
        $endpoint = $this->config->apiBaseUrl() . $this->config->path('oauth');
        $startedAt = hrtime(true);

        try {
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

            if (!is_string($token) || $token === '') {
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
            throw new MoncashConnectionException(
                'Unable to reach MonCash authentication endpoint: ' . $e->getMessage(),
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new AuthenticationException(
                'Unexpected error while authenticating with MonCash: ' . $e->getMessage(),
                previous: $e,
            );
        }
    }

    private function cacheStore(): ?CacheRepository
    {
        if ($this->cache === null || !$this->config->tokenCacheEnabled()) {
            return null;
        }

        return $this->cache->store($this->config->tokenCacheStore());
    }

    private function dispatch(object $event): void
    {
        if ($this->events !== null && $this->config->eventsEnabled()) {
            $this->events->dispatch($event);
        }
    }

    private static function elapsedMs(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
