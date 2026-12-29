<?php

namespace LouCov\LaravelMonCashApi\Http;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use LouCov\LaravelMonCashApi\Support\Config;

/**
 * Builds a pre-configured PendingRequest for a given MonCash endpoint:
 * separate connect / response timeouts, redirects disabled and transient
 * failure retries limited to idempotent endpoints.
 */
final class RequestBuilder
{
    public static function for(HttpFactory $http, Config $config, string $pathKey): PendingRequest
    {
        $request = $http
            ->acceptJson()
            ->connectTimeout($config->httpConnectTimeout())
            ->timeout($config->httpTimeout())
            ->withOptions(['allow_redirects' => false]);

        $retries = $config->isIdempotent($pathKey) ? $config->httpRetries() : 0;

        if ($retries > 0) {
            $request->retry(
                $retries + 1, // Laravel counts the total number of attempts.
                $config->httpRetryWait(),
                fn ($exception) => RetryPolicy::shouldRetry($exception),
                throw: false,
            );
        }

        return $request;
    }
}
