<?php

namespace LouCov\LaravelMonCashApi\Models;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Throwable;

/**
 * Immutable DTO representing the `payment_token` object returned by the
 * MonCash CreatePayment endpoint.
 *
 * Dates are stored as raw strings (e.g. "2019-05-24 12:46:55:107") without
 * timezone information. To avoid any timezone mismatch between the gateway
 * and the application, the effective expiry (`expiresAt()`, `isExpired()`,
 * `secondsUntilExpiry()`) is computed from the token lifetime
 * (`expired - created`) counted from the moment the response was received.
 */
final class PaymentToken
{
    /**
     * Date format used by the MonCash API: "YYYY-MM-DD HH:mm:ss:mmm"
     * where the last segment is milliseconds.
     */
    private const DATE_FORMAT = 'Y-m-d H:i:s:v';

    public readonly string $token;
    public readonly ?CarbonImmutable $receivedAt;

    public function __construct(
        string $token,
        public readonly string $created,
        public readonly string $expired,
        ?DateTimeInterface $receivedAt = null,
        public readonly ?string $timezone = null,
    ) {
        $trimmed = trim($token);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Payment token cannot be empty.');
        }

        $this->token = $trimmed;
        $this->receivedAt = $receivedAt !== null ? CarbonImmutable::instance($receivedAt) : null;
    }

    /**
     * Build a PaymentToken from the raw `payment_token` array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, ?DateTimeInterface $receivedAt = null, ?string $timezone = null): self
    {
        return new self(
            token:      (string) ($data['token']   ?? ''),
            created:    (string) ($data['created'] ?? ''),
            expired:    (string) ($data['expired'] ?? ''),
            receivedAt: $receivedAt,
            timezone:   $timezone,
        );
    }

    /**
     * Creation date as returned by the gateway (interpreted in the gateway
     * timezone, or the application timezone when none is configured).
     */
    public function createdAt(): Carbon
    {
        return $this->parse($this->created, 'created');
    }

    /**
     * Expiration date as returned by the gateway (interpreted in the gateway
     * timezone, or the application timezone when none is configured).
     */
    public function expiredAt(): Carbon
    {
        return $this->parse($this->expired, 'expired');
    }

    /**
     * Token lifetime in seconds (expired - created), independent of any
     * timezone. Null when the dates are missing or unparsable.
     */
    public function ttlSeconds(): ?int
    {
        try {
            return (int) $this->parse($this->created, 'created', 'UTC')
                ->diffInSeconds($this->parse($this->expired, 'expired', 'UTC'), absolute: false);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Effective expiry in the application clock: receivedAt + lifetime when
     * known, otherwise the raw gateway expiry date.
     */
    public function expiresAt(): Carbon
    {
        $ttl = $this->ttlSeconds();

        if ($this->receivedAt !== null && $ttl !== null) {
            return Carbon::instance($this->receivedAt)->addSeconds($ttl);
        }

        return $this->expiredAt();
    }

    /**
     * Whether the token is expired, or will expire within `$leewaySeconds`
     * (use a leeway before redirecting a customer to the hosted page).
     */
    public function isExpired(int $leewaySeconds = 0): bool
    {
        return $this->secondsUntilExpiry() <= max(0, $leewaySeconds);
    }

    /**
     * Seconds remaining before the token expires (negative when already expired).
     */
    public function secondsUntilExpiry(): int
    {
        return (int) Carbon::now()->diffInSeconds($this->expiresAt(), absolute: false);
    }

    /**
     * @return array{token: string, created: string, expired: string}
     */
    public function toArray(): array
    {
        return [
            'token'   => $this->token,
            'created' => $this->created,
            'expired' => $this->expired,
        ];
    }

    private function parse(string $value, string $field, ?string $timezone = null): Carbon
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException("Payment token `$field` date is missing.");
        }

        $tz = $timezone ?? $this->timezone;

        try {
            $date = Carbon::createFromFormat('!' . self::DATE_FORMAT, $value, $tz);
        } catch (Throwable $e) {
            throw new InvalidArgumentException("Invalid payment token `$field` date.", previous: $e);
        }

        // Reject normalization of impossible dates and noncanonical input.
        if (!$date instanceof Carbon || $date->format(self::DATE_FORMAT) !== $value) {
            throw new InvalidArgumentException("Invalid payment token `$field` date.");
        }

        return $date;
    }
}
