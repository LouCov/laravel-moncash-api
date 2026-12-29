<?php

namespace LouCov\LaravelMonCashApi\Services;

use Illuminate\Support\Carbon;
use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Http\MoncashClient;
use LouCov\LaravelMonCashApi\Models\Order;
use LouCov\LaravelMonCashApi\Models\PaymentToken;
use LouCov\LaravelMonCashApi\Responses\PaymentResponse;
use LouCov\LaravelMonCashApi\Support\ResponseContext;

/**
 * Creates payment requests against the MonCash gateway.
 *
 * Note: CreatePayment is never retried on network / 5xx failures — each call
 * opens a new payment session on the gateway side.
 */
class PaymentService
{
    public function __construct(private readonly MoncashClient $client)
    {
    }

    public function create(Order $order): PaymentResponse
    {
        // Validate the redirect before opening a non-idempotent payment session.
        $redirect = $this->client->config()->redirectPrefix();
        $timezone = $this->client->config()->gatewayTimezone();
        $paymentToken = null;

        $data = $this->client->post(
            'create_payment',
            $order->toArray(),
            validator: static function (array $payload) use ($timezone, &$paymentToken): void {
                $receivedAt = Carbon::now();
                $rawToken = $payload['payment_token'] ?? null;
                $token = is_array($rawToken) ? ($rawToken['token'] ?? null) : null;

                if (!is_string($token) || trim($token) === '') {
                    throw new MoncashRequestException(
                        'MonCash CreatePayment response did not contain a valid payment token string.',
                        context: ResponseContext::redact($payload),
                    );
                }

                foreach (['mode', 'path'] as $field) {
                    if (isset($payload[$field]) && !is_string($payload[$field])) {
                        throw new MoncashRequestException("Invalid CreatePayment `$field` field.");
                    }
                }

                $created = $rawToken['created'] ?? null;
                $expired = $rawToken['expired'] ?? null;

                if (!is_string($created) || trim($created) === '' || !is_string($expired) || trim($expired) === '') {
                    throw new MoncashRequestException(
                        'MonCash CreatePayment response did not contain valid payment token dates.',
                        context: ResponseContext::redact($payload),
                    );
                }

                $candidate = PaymentToken::fromArray($rawToken, $receivedAt, $timezone);
                $ttl = $candidate->ttlSeconds();

                if ($ttl === null || $ttl <= 0) {
                    throw new MoncashRequestException(
                        'MonCash CreatePayment response contained an invalid or expired payment token lifetime.',
                        context: ResponseContext::redact($payload),
                    );
                }

                $paymentToken = $candidate;
            },
        );

        /** @var array<string, mixed> $rawToken */
        $rawToken = (array) $data['payment_token'];
        $tokenString = trim((string) $rawToken['token']);
        $paymentToken ??= PaymentToken::fromArray($rawToken, Carbon::now(), $timezone);

        return new PaymentResponse(
            redirectUrl: $redirect . rawurlencode($tokenString),
            paymentToken: $paymentToken,
            mode: (string) ($data['mode'] ?? ''),
            path: (string) ($data['path'] ?? ''),
            timestamp: (int) ($data['timestamp'] ?? 0),
            raw: $data,
        );
    }
}
