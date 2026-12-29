<?php

namespace LouCov\LaravelMonCashApi\Models;

use InvalidArgumentException;
use LouCov\LaravelMonCashApi\Support\Guard;

/**
 * Immutable Receiver DTO sent to the Transfert endpoint.
 */
final class Receiver
{
    public const DESCRIPTION_MAX_LENGTH = 255;

    public function __construct(
        public readonly int $amount,
        public readonly string $receiver,
        public readonly string $desc,
    ) {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Transfer amount must be a positive integer.');
        }

        Guard::identifier($receiver, 'Receiver phone number', 32);

        if (mb_strlen($desc) > self::DESCRIPTION_MAX_LENGTH) {
            throw new InvalidArgumentException('Transfer description cannot exceed ' . self::DESCRIPTION_MAX_LENGTH . ' characters.');
        }
    }

    /**
     * @return array{amount: int, receiver: string, desc: string}
     */
    public function toArray(): array
    {
        return [
            'amount'   => $this->amount,
            'receiver' => $this->receiver,
            'desc'     => $this->desc,
        ];
    }
}
