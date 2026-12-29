<?php

namespace LouCov\LaravelMonCashApi\Responses;

final class PrefundedBalanceResponse
{
    /** @param array<string, mixed> $balance @param array<string, mixed> $raw */
    public function __construct(public readonly array $balance, public readonly array $raw)
    {
    }

    public function amount(): ?float
    {
        $value = $this->balance['balance'] ?? null;

        return (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)))
            ? (float) $value
            : null;
    }

    public function message(): ?string
    {
        $message = $this->balance['message'] ?? null;

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }
}
