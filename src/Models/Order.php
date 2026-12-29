<?php

namespace LouCov\LaravelMonCashApi\Models;

use InvalidArgumentException;
use LouCov\LaravelMonCashApi\Support\Guard;

/**
 * Immutable payment Order DTO sent to the CreatePayment endpoint.
 *
 * MonCash only accepts whole gourdes (HTG): the amount is a positive int.
 */
final class Order
{
    public function __construct(
        public readonly int $amount,
        public readonly string $orderId,
    ) {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Order amount must be a positive integer.');
        }

        Guard::identifier($orderId, 'Order id');
    }

    /**
     * Build an order from an amount coming from user input, a decimal column
     * or a float, refusing any fractional part instead of silently rounding.
     */
    public static function fromAmount(int|float|string $amount, string $orderId): self
    {
        $whole = Guard::wholeAmount($amount);

        if ($whole === null) {
            throw new InvalidArgumentException('MonCash only accepts whole HTG amounts (no cents).');
        }

        return new self($whole, $orderId);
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
