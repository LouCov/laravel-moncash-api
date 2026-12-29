<?php

namespace LouCov\LaravelMonCashApi\Responses;

final class TransferStatusResponse
{
    /** @param array<string, mixed> $raw */
    public function __construct(public readonly string $status, public readonly array $raw)
    {
    }

    public function isSuccessful(): bool
    {
        return strcasecmp($this->status, 'successful') === 0;
    }
}
