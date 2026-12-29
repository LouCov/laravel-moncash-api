<?php

namespace LouCov\LaravelMonCashApi\Models;

use InvalidArgumentException;
use LouCov\LaravelMonCashApi\Support\Guard;

/**
 * Immutable Receiver DTO sent to the Transfert endpoint.
 *
 * MonCash only accepts whole gourdes (HTG) and expects a unique `reference`
 * so the payout can be traced if the HTTP response is lost after sending.
 */
final class Receiver
{
    public const DESCRIPTION_MAX_LENGTH = 255;
    public const REFERENCE_MAX_LENGTH = 64;

    public readonly int $amount;

    public readonly string $reference;

    public function __construct(
        mixed $amount,
        public readonly string $receiver,
        public readonly string $desc = '',
        ?string $reference = null,
    ) {
        $whole = Guard::wholeAmount($amount);

        if ($whole === null) {
            throw new InvalidArgumentException('MonCash only accepts whole HTG amounts (no cents or booleans).');
        }

        if ($whole <= 0) {
            throw new InvalidArgumentException('Transfer amount must be a positive integer.');
        }

        Guard::phoneNumber($receiver, 'Receiver phone number');

        if (mb_strlen($desc) > self::DESCRIPTION_MAX_LENGTH) {
            throw new InvalidArgumentException('Transfer description cannot exceed ' . self::DESCRIPTION_MAX_LENGTH . ' characters.');
        }

        if ($reference === null) {
            $this->reference = bin2hex(random_bytes(16));
        } else {
            Guard::identifier($reference, 'Transfer reference', self::REFERENCE_MAX_LENGTH);

            if (trim($reference) !== $reference) {
                throw new InvalidArgumentException('Transfer reference cannot have leading or trailing whitespace.');
            }

            $this->reference = $reference;
        }

        $this->amount = $whole;
    }

    /**
     * Build a transfer payload from an amount coming from user input, a
     * decimal column or a float, refusing any fractional or non-numeric value.
     */
    public static function fromAmount(
        mixed $amount,
        string $receiver,
        string $desc = '',
        ?string $reference = null,
    ): self {
        return new self($amount, $receiver, $desc, $reference);
    }

    /**
     * @return array{amount: int, receiver: string, desc: string, reference: string}
     */
    public function toArray(): array
    {
        return [
            'amount'    => $this->amount,
            'receiver'  => $this->receiver,
            'desc'      => $this->desc,
            'reference' => $this->reference,
        ];
    }
}
