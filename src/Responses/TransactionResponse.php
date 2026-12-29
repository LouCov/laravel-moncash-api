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
        $value = $this->payment['transaction_id'] ?? null;

        return $value !== null ? (string) $value : null;
    }

    public function reference(): ?string
    {
        $value = $this->payment['reference'] ?? null;

        return $value !== null ? (string) $value : null;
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
        $value = $this->payment['message'] ?? null;

        return $value !== null ? (string) $value : null;
    }

    public function payer(): ?string
    {
        $value = $this->payment['payer'] ?? null;

        return $value !== null ? (string) $value : null;
    }

    /**
     * Whether MonCash reports the payment as completed.
     */
    public function isSuccessful(): bool
    {
        return strcasecmp(trim((string) $this->message()), self::SUCCESS_MESSAGE) === 0
            && $this->transactionId() !== null;
    }

    /**
     * Server-side verification helper: the payment is successful AND belongs
     * to the expected order AND has the expected amount (and transaction id
     * when provided). Use it before marking an order as paid.
     */
    public function matches(string $expectedReference, int $expectedCost, ?string $expectedTransactionId = null): bool
    {
        if (!$this->isSuccessful()) {
            return false;
        }

        if ($this->reference() !== $expectedReference || $this->cost() !== $expectedCost) {
            return false;
        }

        return $expectedTransactionId === null || $this->transactionId() === $expectedTransactionId;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->raw + ['payment' => $this->payment];
    }
}
