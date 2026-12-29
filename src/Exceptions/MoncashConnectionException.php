<?php

namespace LouCov\LaravelMonCashApi\Exceptions;

/**
 * Raised when the HTTP transport to MonCash fails (DNS, timeout, TLS...).
 *
 * Always considered retryable: no response was received from the gateway.
 */
class MoncashConnectionException extends MoncashException
{
    public function isRetryable(): bool
    {
        return true;
    }
}
