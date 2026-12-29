<?php

namespace LouCov\LaravelMonCashApi\Models;

use InvalidArgumentException;
use LouCov\LaravelMonCashApi\Support\Guard;

/**
 * Immutable payment Order DTO sent to the CreatePayment endpoint.
 *
 * MonCash only accepts whole gourdes (HTG): the amount is a positive int,
 * validated before PHP can implicitly coerce floats or booleans.
 */
final class Order
{
    public readonly int $amount;

    public function __construct(
        mixed $amount,
        public readonly string $orderId,
    ) {
        $whole = Guard::wholeAmount($amount);

        if ($whole === null) {
            throw new InvalidArgumentException('MonCash only accepts whole HTG amounts (no cents or booleans).');
        }

        if ($whole <= 0) {
            throw new InvalidArgumentException('Order amount must be a positive integer.');
        }

        Guard::identifier($orderId, 'Order id');
        $this->amount = $whole;
    }

    /**
     * Build an order from an amount coming from user input, a decimal column
     * or a float, refusing any fractional or non-numeric value.
     */
    public static function fromAmount(mixed $amount, string $orderId): self
    {
        return new self($amount, $orderId);
    }

    /**
     * @return array{amount: int, orderId: string}
     */
    public function toArray(): array
    {
        return [
            'amount'  => $this->amount,
            'orderId' => $this->orderId,
        ];
    }
}
