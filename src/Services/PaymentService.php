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
 * Note: CreatePayment is never retried automatically — each call opens a
 * new payment session on the gateway side.
 */
class PaymentService
{
    public function __construct(private readonly MoncashClient $client)
    {
    }

    public function create(Order $order): PaymentResponse
    {
        $data = $this->client->post('create_payment', $order->toArray());
        $receivedAt = Carbon::now();

        $rawToken = (array) ($data['payment_token'] ?? []);
        $tokenString = (string) ($rawToken['token'] ?? '');

        if ($tokenString === '') {
            throw new MoncashRequestException(
                'MonCash CreatePayment response did not contain a payment token.',
                context: ResponseContext::redact($data),
            );
        }

        $paymentToken = PaymentToken::fromArray(
            $rawToken,
            $receivedAt,
            $this->client->config()->gatewayTimezone(),
        );

        return new PaymentResponse(
            redirectUrl: $this->client->redirectUrl($tokenString),
            paymentToken: $paymentToken,
            mode: (string) ($data['mode'] ?? ''),
            path: (string) ($data['path'] ?? ''),
            timestamp: (int) ($data['timestamp'] ?? 0),
            raw: $data,
        );
    }
}
