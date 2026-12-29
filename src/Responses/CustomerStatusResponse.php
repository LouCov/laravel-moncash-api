<?php

namespace LouCov\LaravelMonCashApi\Responses;

final class CustomerStatusResponse
{
    /**
     * @param list<string> $statuses
     * @param array<string, mixed> $raw
     */
    public function __construct(public readonly ?string $type, public readonly array $statuses, public readonly array $raw)
    {
    }

    public function isRegistered(): bool
    {
        return in_array('registered', array_map('strtolower', $this->statuses), true);
    }

    public function isActive(): bool
    {
        return in_array('active', array_map('strtolower', $this->statuses), true);
    }

    public function isFullyVerified(): bool
    {
        $normalized = preg_replace('/[\s\-_]+/', '', strtolower((string) $this->type)) ?? '';

        return in_array($normalized, ['fullykyc', 'fullkyc', 'fullykc'], true);
    }
}
