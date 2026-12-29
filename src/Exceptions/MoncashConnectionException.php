<?php

namespace LouCov\LaravelMonCashApi\Exceptions;

use Throwable;

/**
 * Raised when the HTTP transport to MonCash fails (DNS, timeout, TLS...).
 *
 * Retryable by default on idempotent operations, but marked non-retryable
 * on non-idempotent operations (e.g. `transfer`) where the gateway may have
 * already processed the request before the connection dropped.
 */
class MoncashConnectionException extends MoncashException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        array $context = [],
        bool $retryable = true,
    ) {
        parent::__construct($message, $code, $previous, $context);
        $this->retryableOverride = $retryable;
    }
}
