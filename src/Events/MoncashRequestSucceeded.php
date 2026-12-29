<?php

namespace LouCov\LaravelMonCashApi\Events;

/**
 * Dispatched after a successful call to a MonCash endpoint.
 *
 * Never carries credentials, access tokens nor request payloads.
 */
final class MoncashRequestSucceeded
{
    public function __construct(
        public readonly string $endpoint,
        public readonly string $url,
        public readonly int $status,
        public readonly int $durationMs,
        public readonly bool $sandbox,
    ) {
    }
}
