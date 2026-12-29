<?php

namespace LouCov\LaravelMonCashApi\Http;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashException;
use Throwable;

/**
 * Decides whether an HTTP attempt failed for a transient reason and may be
 * retried (only ever used for idempotent endpoints).
 */
final class RetryPolicy
{
    public static function shouldRetry(?Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if ($exception instanceof RequestException) {
            return in_array($exception->response->status(), MoncashException::RETRYABLE_STATUSES, true);
        }

        return false;
    }
}
