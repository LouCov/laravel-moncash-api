<?php

namespace LouCov\LaravelMonCashApi\Http;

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
 * - On `401` the cached access token is discarded and the request is sent
 *   once more with a fresh token.
 * - Transient failures are retried only for idempotent endpoints (see
 *   RequestBuilder / RetryPolicy).
 * - Error contexts are sanitized (see ResponseContext).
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
     * decoded response body. Throws on any non-success status.
     *
     * @param  array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function post(string $pathKey, array $payload): array
    {
        $url = $this->config->apiBaseUrl() . $this->config->path($pathKey);
        $startedAt = hrtime(true);

        try {
            $this->config->assertEnvironmentIsAllowed();

            $response = $this->send($pathKey, $url, $payload, $this->auth->getAccessToken());

            // The token was revoked or expired: drop it and retry exactly once.
            if ($response->status() === 401) {
                $this->auth->forgetAccessToken();
                $response = $this->send($pathKey, $url, $payload, $this->auth->getAccessToken());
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
     * Build an absolute redirect URL for the hosted payment page.
     */
    public function redirectUrl(string $token): string
    {
        return $this->config->redirectBaseUrl() . $this->config->path('redirect') . rawurlencode($token);
    }

    public function config(): Config
    {
        return $this->config;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function send(string $pathKey, string $url, array $payload, string $token): Response
    {
        try {
            return RequestBuilder::for($this->http, $this->config, $pathKey)
                ->withToken($token)
                ->asJson()
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            throw new MoncashConnectionException(
                "Unable to reach MonCash endpoint `$url`: " . $e->getMessage(),
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new MoncashRequestException(
                "Unexpected error while calling MonCash endpoint `$url`: " . $e->getMessage(),
                previous: $e,
            );
        }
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
