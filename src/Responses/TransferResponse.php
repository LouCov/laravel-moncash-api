<?php

namespace LouCov\LaravelMonCashApi\Responses;

use LouCov\LaravelMonCashApi\Support\Guard;

/**
 * Response returned by TransferService::send().
 */
final class TransferResponse
{
    /**
     * Status message returned by MonCash for a completed transfer.
     */
    public const SUCCESS_MESSAGE = 'successful';

    /**
     * @param array<string, mixed> $transfer      Raw transfer object.
     * @param array<string, mixed> $raw           Raw API response body.
     * @param string|null          $sentReference Reference sent in the request (fallback when Digicel omits it in the response).
     */
    public function __construct(
        public readonly array $transfer,
        public readonly array $raw,
        private readonly ?string $sentReference = null,
    ) {
    }

    public function transactionId(): ?string
    {
        return self::nonEmptyString($this->transfer['transaction_id'] ?? null);
    }

    public function amount(): ?int
    {
        return Guard::wholeAmount($this->transfer['amount'] ?? null);
    }

    public function receiver(): ?string
    {
        return self::nonEmptyString($this->transfer['receiver'] ?? null);
    }

    /**
     * Reference echoed by MonCash, falling back to the reference sent with the
     * request so auto-generated references remain accessible to the caller.
     */
    public function reference(): ?string
    {
        return self::nonEmptyString($this->transfer['reference'] ?? null)
            ?? self::nonEmptyString($this->sentReference);
    }

    public function message(): ?string
    {
        return self::nonEmptyString($this->transfer['message'] ?? null);
    }

    /**
     * Whether MonCash reports the transfer as completed with a valid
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
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->raw + ['transfer' => $this->transfer];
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
