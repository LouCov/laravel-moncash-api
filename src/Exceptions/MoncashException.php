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
     * HTTP statuses considered transient: the same call may succeed later
     * (unless the operation was a non-idempotent money transfer whose outcome
     * is uncertain).
     */
    public const RETRYABLE_STATUSES = [408, 429, 500, 502, 503, 504];

    protected ?bool $retryableOverride = null;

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
     * Merge authoritative diagnostic metadata (e.g. `transfer_reference`) into
     * the exception context, taking precedence over raw response keys.
     *
     * @param  array<string, mixed> $extra
     * @return $this
     */
    public function withContext(array $extra): static
    {
        $this->context = $extra + $this->context;

        return $this;
    }

    /**
     * Force `isRetryable()` to return false (used on money transfer errors
     * whose execution state on the gateway is uncertain).
     *
     * @return $this
     */
    public function markNonRetryable(): static
    {
        $this->retryableOverride = false;

        return $this;
    }

    /**
     * Transfer reference attached to this error when the exception occurred
     * during `transfer()`, allowing callers to reconcile the payout before
     * deciding whether to re-issue it.
     */
    public function transferReference(): ?string
    {
        $ref = $this->context['transfer_reference'] ?? null;

        return is_string($ref) && trim($ref) !== '' ? $ref : null;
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
     * Whether retrying the same operation later is safe and may succeed
     * (gateway outage, rate limiting, network failure on idempotent calls).
     * Always false for transfer failures whose outcome on MonCash is uncertain.
     */
    public function isRetryable(): bool
    {
        if ($this->retryableOverride !== null) {
            return $this->retryableOverride;
        }

        return in_array($this->statusCode(), self::RETRYABLE_STATUSES, true);
    }

    /**
     * Whether the gateway rejected the credentials or the access token (HTTP 401).
     */
    public function isAuthError(): bool
    {
        return $this->statusCode() === 401;
    }

    /**
     * Whether the gateway returned HTTP 403 Forbidden. Note: MonCash also
     * uses 403 for business limits such as Maximum Account Balance on
     * transfers, so 403 is intentionally distinct from `isAuthError()`.
     */
    public function isForbidden(): bool
    {
        return $this->statusCode() === 403;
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
