<?php

namespace LouCov\LaravelMonCashApi\Support;

use InvalidArgumentException;

/**
 * Input guards shared by the DTOs and services.
 */
final class Guard
{
    public const IDENTIFIER_MAX_LENGTH = 128;

    /**
     * Validate an identifier (order id, transaction id, phone number...) that
     * will be sent to the gateway: non-empty, bounded length, no control
     * characters. The value itself is never altered.
     */
    public static function identifier(string $value, string $label, int $maxLength = self::IDENTIFIER_MAX_LENGTH): string
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException("$label cannot be empty.");
        }

        if (strlen($value) > $maxLength) {
            throw new InvalidArgumentException("$label cannot exceed $maxLength characters.");
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException("$label contains forbidden control characters.");
        }

        return $value;
    }

    /**
     * Strictly convert a gateway amount to an integer number of gourdes.
     *
     * Returns null when the value is missing or has a fractional part,
     * instead of silently truncating it (150.5 must never become 150).
     */
    public static function wholeAmount(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return is_finite($value) && floor($value) === $value ? (int) $value : null;
        }

        if (is_string($value) && preg_match('/^\s*(-?\d+)(?:\.0+)?\s*$/', $value, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }
}
