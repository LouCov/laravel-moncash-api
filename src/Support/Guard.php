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
     * Validate an identifier (order id, transaction id, reference...) that
     * will be sent to the gateway: non-empty, bounded length, no control
     * characters or surrounding whitespace. The value itself is never altered.
     */
    public static function identifier(string $value, string $label, int $maxLength = self::IDENTIFIER_MAX_LENGTH): string
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException("$label cannot be empty.");
        }

        if (trim($value) !== $value) {
            throw new InvalidArgumentException("$label cannot have leading or trailing whitespace.");
        }

        if (strlen($value) > $maxLength) {
            throw new InvalidArgumentException("$label cannot exceed $maxLength characters.");
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException("$label contains forbidden control characters.");
        }

        return $value;
    }

    /** Preserve identifiers exactly, including leading zeroes, when verifying a gateway response. */
    public static function responseIdentifier(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        try {
            return self::identifier((string) $value, 'Gateway identifier');
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Validate a MonCash account phone number (digits with optional `+`,
     * spaces, hyphens or parentheses; 8 to 15 digits total per E.164 / local
     * Haiti numbering).
     */
    public static function phoneNumber(string $value, string $label = 'Receiver phone number'): string
    {
        self::identifier($value, $label, 32);

        if (preg_match('/^\+?[0-9][0-9 \-()]{6,30}$/', $value) !== 1) {
            throw new InvalidArgumentException("$label must be a valid phone number.");
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';
        $length = strlen($digits);

        if ($length < 8 || $length > 15) {
            throw new InvalidArgumentException("$label must contain between 8 and 15 digits.");
        }

        return $value;
    }

    public static function isValidPhoneNumber(string $value): bool
    {
        try {
            self::phoneNumber($value);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Normalize a phone number for strict comparison:
     * - keeps digits only, stripping an international `00` dial prefix
     * - expands local 8-digit Haitian numbers (`37000000`) with `509`
     * - preserves every other country prefix so `50237000000` never matches
     *   `50937000000`.
     */
    public static function normalizePhone(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        if (str_starts_with($digits, '00') && strlen($digits) > 10) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) === 8) {
            return '509' . $digits;
        }

        return $digits;
    }

    /**
     * Strictly convert a gateway amount to an integer number of gourdes.
     *
     * Returns null when the value is missing, has a fractional part, or
     * exceeds PHP's integer range (never silently truncated or saturated).
     */
    public static function wholeAmount(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            if (!is_finite($value) || floor($value) !== $value) {
                return null;
            }

            // Note: on 64-bit PHP `(float) PHP_INT_MAX` rounds up to 2^63, so
            // `< (float) PHP_INT_MAX` is required to prevent int cast overflow.
            if ($value < (float) PHP_INT_MIN || $value >= (float) PHP_INT_MAX) {
                return null;
            }

            return (int) $value;
        }

        if (is_string($value) && preg_match('/^\s*(-?\d+)(?:\.0+)?\s*$/', $value, $m) === 1) {
            $raw = $m[1];
            $negative = $raw[0] === '-';
            $unsigned = ltrim($raw, '-0');

            if ($unsigned === '') {
                return 0;
            }

            $normalized = ($negative ? '-' : '') . $unsigned;
            $parsed = filter_var($normalized, FILTER_VALIDATE_INT);

            return $parsed !== false ? $parsed : null;
        }

        return null;
    }
}
