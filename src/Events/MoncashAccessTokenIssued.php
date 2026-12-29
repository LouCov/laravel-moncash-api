<?php

namespace LouCov\LaravelMonCashApi\Events;

/**
 * Dispatched every time a NEW OAuth access token is obtained from MonCash
 * (cache misses and forced refreshes). The token itself is never exposed.
 */
final class MoncashAccessTokenIssued
{
    public function __construct(
        public readonly bool $sandbox,
        public readonly int $expiresIn,
        public readonly int $cachedForSeconds,
    ) {
    }
}
