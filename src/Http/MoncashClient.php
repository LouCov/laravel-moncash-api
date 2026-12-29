<?php

namespace LouCov\LaravelMonCashApi\Http;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use LouCov\LaravelMonCashApi\Authentication;
use LouCov\LaravelMonCashApi\Events\MoncashRequestFailed;
use LouCov\LaravelMonCashApi\Events\MoncashRequestSucceeded;
use LouCov\LaravelMonCashApi\Exceptions\MoncashConnectionException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Support\Config;
use LouCov\LaravelMonCashApi\Support\ResponseContext;
use Throwable;

/**
 * Thin HTTP client that authenticates requests against the MonCash gateway.
 *
 * - On `401` (expired/revoked bearer token, rejected at the OAuth filter
 *   before any gateway action executes), the rejected token is evicted only
 *   if it is still the cached one and the request is sent once more with a
 *   fresh token.
 * - Transient network / `5xx` / `429` failures are retried ONLY for
 *   idempotent endpoints (see RequestBuilder / RetryPolicy), and every
 *   exception raised on a non-idempotent endpoint reports
 *   `isRetryable() === false`.
 * - Optional domain `$validator` runs before `MoncashRequestSucceeded` is
 *   dispatched so malformed HTTP 200 payloads emit `MoncashRequestFailed`.
 * - Listener exceptions are isolated so observability failures can never
 *   mask the outcome of a payment or transfer.
 */
class MoncashClient
{
    public function __construct(
        private readonly Config $config,
        private readonly HttpFactory $http,
        private readonly Authentication $auth,
        private readonly ?Dispatcher $events = null,
    ) {
    }

    /**
     * POST JSON to an API path (from the `paths` config key) and return the
     * decoded response body. Throws on any non-success status or failed
     * domain validation.
     *
     * @param  array<string, mixed>                      $payload
     * @param  (Closure(array<string, mixed>): void)|null $validator
     * @param  array<string, mixed>                      $errorContext
     * @return array<string, mixed>
     */
    public function post(
        string $pathKey,
        array $payload,
        ?Closure $validator = null,
        array $errorContext = [],
    ): array {
        $url = '';
        $requestSent = false;
        $startedAt = hrtime(true);

        try {
            $url = $this->config->apiBaseUrl() . $this->config->path($pathKey);
            $this->config->assertEnvironmentIsAllowed();

            $token = $this->auth->getAccessToken();
            $requestSent = true;
            $response = $this->send($pathKey, $url, $payload, $token);

            // The token was revoked or expired before the gateway executed the
            // request (RFC 9110 §15.5.2): evict it only if another worker has
            // not already refreshed it, then replay once with a fresh token.
            if ($response->status() === 401) {
                $requestSent = false;
                $freshToken = $this->auth->refreshAccessTokenIfMatches($token);
                $requestSent = true;
                $response = $this->send($pathKey, $url, $payload, $freshToken);

                if ($response->status() === 401) {
                    try {
                        $this->auth->forgetAccessTokenIfMatches($freshToken);
                    } catch (MoncashException) {
                        // Cache cleanup must not mask the final gateway rejection.
                    }
                }
            }

            if (!$response->successful()) {
                throw new MoncashRequestException(
                    "MonCash request to `$pathKey` failed with HTTP status {$response->status()}.",
                    code: $response->status(),
                    context: ResponseContext::fromResponse($response),
                );
            }

            $data = json_decode($response->body(), true);

            if (!is_array($data)) {
                throw new MoncashRequestException(
                    "MonCash request to `$pathKey` returned a non-JSON response.",
                    code: $response->status(),
                    context: ResponseContext::fromResponse($response),
                );
            }

            if ($validator !== null) {
                try {
                    $validator($data);
                } catch (MoncashException $e) {
                    if ($e->statusCode() === null) {
                        throw new MoncashRequestException(
                            $e->getMessage(),
                            code: $response->status(),
                            context: $e->context(),
                        );
                    }

                    throw $e;
                }
            }
        } catch (MoncashException $e) {
            if ($errorContext !== []) {
                $e->withContext($errorContext);
            }

            if (!$this->config->isIdempotent($pathKey) && $requestSent) {
                $e->markNonRetryable();
            }

            $this->dispatch(new MoncashRequestFailed(
                $pathKey, $url, $e->statusCode(), self::elapsedMs($startedAt), $this->config->isSandbox(), $e,
            ));

            throw $e;
        }

        $this->dispatch(new MoncashRequestSucceeded(
            $pathKey, $url, $response->status(), self::elapsedMs($startedAt), $this->config->isSandbox(),
        ));

        return $data;
    }

    /**
     * GET JSON from an API path and return the decoded response body.
     *
     * @param (Closure(array<string, mixed>): void)|null $validator
     * @return array<string, mixed>
     */
    public function get(string $pathKey, ?Closure $validator = null): array
    {
        $url = '';
        $startedAt = hrtime(true);

        try {
            $url = $this->config->apiBaseUrl() . $this->config->path($pathKey);
            $this->config->assertEnvironmentIsAllowed();
            $token = $this->auth->getAccessToken();
            $response = $this->sendGet($pathKey, $url, $token);

            if ($response->status() === 401) {
                $freshToken = $this->auth->refreshAccessTokenIfMatches($token);
                $response = $this->sendGet($pathKey, $url, $freshToken);

                if ($response->status() === 401) {
                    try {
                        $this->auth->forgetAccessTokenIfMatches($freshToken);
                    } catch (MoncashException) {
                        // Preserve the final gateway rejection if cache cleanup fails.
                    }
                }
            }

            if (!$response->successful()) {
                throw new MoncashRequestException(
                    "MonCash request to `$pathKey` failed with HTTP status {$response->status()}.",
                    code: $response->status(),
                    context: ResponseContext::fromResponse($response),
                );
            }

            $data = json_decode($response->body(), true);
            if (!is_array($data)) {
                throw new MoncashRequestException(
                    "MonCash request to `$pathKey` returned a non-JSON response.",
                    code: $response->status(),
                    context: ResponseContext::fromResponse($response),
                );
            }

            if ($validator !== null) {
                try {
                    $validator($data);
                } catch (MoncashException $e) {
                    if ($e->statusCode() === null) {
                        throw new MoncashRequestException(
                            $e->getMessage(),
                            code: $response->status(),
                            context: $e->context(),
                        );
                    }

                    throw $e;
                }
            }
        } catch (MoncashException $e) {
            $this->dispatch(new MoncashRequestFailed(
                $pathKey, $url, $e->statusCode(), self::elapsedMs($startedAt), $this->config->isSandbox(), $e,
            ));

            throw $e;
        }

        $this->dispatch(new MoncashRequestSucceeded(
            $pathKey, $url, $response->status(), self::elapsedMs($startedAt), $this->config->isSandbox(),
        ));

        return $data;
    }

    /**
     * @throws MoncashConnectionException
     */
    private function sendGet(string $pathKey, string $url, #[\SensitiveParameter] string $token): Response
    {
        try {
            return RequestBuilder::for($this->http, $this->config, $pathKey)
                ->withToken($token)
                ->get($url);
        } catch (ConnectionException $e) {
            throw new MoncashConnectionException(
                "Unable to reach MonCash endpoint `$url`: " . ResponseContext::sanitizeText($e->getMessage()),
                retryable: $this->config->isIdempotent($pathKey),
            );
        } catch (Throwable $e) {
            throw new MoncashRequestException(
                "Unexpected error while calling MonCash endpoint `$url`: " . ResponseContext::sanitizeText($e->getMessage()),
            );
        }
    }

    /**
     * Build an absolute redirect URL for the hosted payment page.
     */
    public function redirectUrl(string $token): string
    {
        return $this->config->redirectPrefix() . rawurlencode($token);
    }

    public function config(): Config
    {
        return $this->config;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function send(
        string $pathKey,
        string $url,
        array $payload,
        #[\SensitiveParameter] string $token,
    ): Response {
        try {
            return RequestBuilder::for($this->http, $this->config, $pathKey)
                ->withToken($token)
                ->asJson()
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            // Do not attach the underlying Guzzle exception as `$previous`,
            // as its request object may hold the Authorization Bearer header.
            throw new MoncashConnectionException(
                "Unable to reach MonCash endpoint `$url`: " . ResponseContext::sanitizeText($e->getMessage()),
                retryable: $this->config->isIdempotent($pathKey),
            );
        } catch (Throwable $e) {
            throw new MoncashRequestException(
                "Unexpected error while calling MonCash endpoint `$url`: " . ResponseContext::sanitizeText($e->getMessage()),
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
            // Observability listener failures must never mask a completed
            // payment/transfer or replace the original MoncashException.
        }
    }

    private static function elapsedMs(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
