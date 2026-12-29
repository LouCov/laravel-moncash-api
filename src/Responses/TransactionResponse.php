<?php

namespace LouCov\LaravelMonCashApi\Responses;

use LouCov\LaravelMonCashApi\Support\Guard;

/**
 * Response returned by TransactionService::findByTransactionId() and
 * findByOrderId().
 */
final class TransactionResponse
{
    /**
     * Status message returned by MonCash for a completed payment.
     */
    public const SUCCESS_MESSAGE = 'successful';

    /**
     * @param array<string, mixed> $payment Raw payment object.
     * @param array<string, mixed> $raw     Raw API response body.
     */
    public function __construct(
        public readonly array $payment,
        public readonly array $raw,
    ) {
    }

    public function transactionId(): ?string
    {
        return self::nonEmptyString($this->payment['transaction_id'] ?? null);
    }

    public function reference(): ?string
    {
        return self::nonEmptyString($this->payment['reference'] ?? null);
    }

    /**
     * Amount in whole HTG. Returns null when missing or when the gateway
     * returned a fractional amount (never silently truncated).
     */
    public function cost(): ?int
    {
        return Guard::wholeAmount($this->payment['cost'] ?? null);
    }

    public function message(): ?string
    {
        return self::nonEmptyString($this->payment['message'] ?? null);
    }

    public function payer(): ?string
    {
        return self::nonEmptyString($this->payment['payer'] ?? null);
    }

    /**
     * Whether MonCash reports the payment as completed with a valid
     * non-empty transaction id.
     */
    public function isSuccessful(): bool
    {
        $message = $this->message();

        return $message !== null
            && strcasecmp($message, self::SUCCESS_MESSAGE) === 0
            && $this->transactionId() !== null;
    }

    /**
     * Server-side verification helper: the payment is successful AND belongs
     * to the expected order AND has the expected whole-HTG amount (and
     * transaction id when provided). Fractional expected amounts are rejected
     * even when called without `strict_types=1`.
     */
    public function matches(
        string $expectedReference,
        mixed $expectedCost,
        ?string $expectedTransactionId = null,
    ): bool {
        $trimmedReference = trim($expectedReference);
        $wholeExpectedCost = Guard::wholeAmount($expectedCost);

        if (!$this->isSuccessful() || $trimmedReference === '' || $wholeExpectedCost === null || $wholeExpectedCost <= 0) {
            return false;
        }

        if ($this->reference() !== $trimmedReference || $this->cost() !== $wholeExpectedCost) {
            return false;
        }

        if ($expectedTransactionId === null) {
            return true;
        }

        $trimmedTransactionId = trim($expectedTransactionId);

        return $trimmedTransactionId !== '' && $this->transactionId() === $trimmedTransactionId;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->raw + ['payment' => $this->payment];
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
