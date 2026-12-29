<?php

namespace LouCov\LaravelMonCashApi\Events;

use LouCov\LaravelMonCashApi\Exceptions\MoncashException;

/**
 * Dispatched when a call to a MonCash endpoint fails (network error,
 * non-success HTTP status or invalid response body).
 *
 * `$exception->context()` is already sanitized (see ResponseContext).
 */
final class MoncashRequestFailed
{
    public function __construct(
        public readonly string $endpoint,
        public readonly string $url,
        public readonly ?int $status,
        public readonly int $durationMs,
        public readonly bool $sandbox,
        public readonly MoncashException $exception,
    ) {
    }
}
