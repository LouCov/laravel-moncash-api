<?php

namespace LouCov\LaravelMonCashApi\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Base exception for every error raised by the MonCash package.
 *
 * When the error comes from an HTTP response, the exception code is the
 * HTTP status and `context()` holds a sanitized summary of the response
 * body (secrets redacted, non-JSON bodies reduced to a short excerpt).
 */
class MoncashException extends RuntimeException
{
    /**
     * HTTP statuses considered transient: the same call may succeed later.
     */
    public const RETRYABLE_STATUSES = [408, 429, 500, 502, 503, 504];

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        protected array $context = []
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }

    /**
     * HTTP status returned by MonCash, or null when the error did not come
     * from an HTTP response (configuration, network...).
     */
    public function statusCode(): ?int
    {
        $code = (int) $this->getCode();

        return $code >= 100 && $code <= 599 ? $code : null;
    }

    /**
     * Whether retrying the same operation later may succeed (gateway outage,
     * rate limiting, network failure).
     */
    public function isRetryable(): bool
    {
        return in_array($this->statusCode(), self::RETRYABLE_STATUSES, true);
    }

    /**
     * Whether the gateway rejected the credentials or the access token.
     */
    public function isAuthError(): bool
    {
        return in_array($this->statusCode(), [401, 403], true);
    }

    /**
     * Whether the requested resource (order / transaction) does not exist.
     */
    public function isNotFound(): bool
    {
        return $this->statusCode() === 404;
    }

    /**
     * Whether the gateway rejected the request itself (4xx).
     */
    public function isClientError(): bool
    {
        $status = $this->statusCode();

        return $status !== null && $status >= 400 && $status < 500;
    }
}
