<?php

namespace LouCov\LaravelMonCashApi\Services;

use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Http\MoncashClient;
use LouCov\LaravelMonCashApi\Responses\TransactionResponse;
use LouCov\LaravelMonCashApi\Support\Guard;
use LouCov\LaravelMonCashApi\Support\ResponseContext;

/**
 * Retrieves payment/transaction details from the MonCash gateway.
 *
 * Identifiers are validated (non-empty, bounded length, no control
 * characters) because they frequently come from unauthenticated callback
 * query strings, and the returned identifier is verified against the one
 * requested before emitting `MoncashRequestSucceeded`.
 */
class TransactionService
{
    public function __construct(private readonly MoncashClient $client)
    {
    }

    public function findByTransactionId(string $transactionId): TransactionResponse
    {
        Guard::identifier($transactionId, 'Transaction id');

        return $this->fetch('retrieve_transaction', ['transactionId' => $transactionId], 'transaction_id', $transactionId);
    }

    public function findByOrderId(string $orderId): TransactionResponse
    {
        Guard::identifier($orderId, 'Order id');

        return $this->fetch('retrieve_order', ['orderId' => $orderId], 'reference', $orderId);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function fetch(string $pathKey, array $payload, string $expectedField, string $expectedValue): TransactionResponse
    {
        $response = null;

        $data = $this->client->post(
            $pathKey,
            $payload,
            validator: static function (#[\SensitiveParameter] array $body) use ($expectedField, $expectedValue, &$response): void {
                $payment = $body['payment'] ?? null;

                if (!is_array($payment)) {
                    throw new MoncashRequestException(
                        'MonCash RetrievePayment response did not contain a payment object.',
                        context: ResponseContext::redact($body),
                    );
                }

                $candidate = new TransactionResponse(
                    payment: $payment,
                    raw: $body,
                );

                if ($candidate->transactionId() === null && $candidate->reference() === null) {
                    throw new MoncashRequestException(
                        'MonCash RetrievePayment response did not contain valid payment identifiers.',
                        context: ResponseContext::redact($body),
                    );
                }

                if ($candidate->message() === null) {
                    throw new MoncashRequestException(
                        'MonCash RetrievePayment response did not contain a valid payment status message.',
                        context: ResponseContext::redact($body),
                    );
                }

                if (array_key_exists('cost', $payment) && $payment['cost'] !== null && $candidate->cost() === null) {
                    throw new MoncashRequestException(
                        'MonCash RetrievePayment response contained an invalid payment cost.',
                        context: ResponseContext::redact($body),
                    );
                }

                if (
                    strtolower($candidate->message()) === 'successful'
                    && (
                        $candidate->transactionId() === null
                        || $candidate->reference() === null
                        || $candidate->cost() === null
                        || $candidate->cost() <= 0
                    )
                ) {
                    throw new MoncashRequestException(
                        'MonCash RetrievePayment response reported a successful payment with incomplete or invalid payment details.',
                        context: ResponseContext::redact($body),
                    );
                }

                if ($expectedField === 'transaction_id' && $candidate->transactionId() !== $expectedValue) {
                    throw new MoncashRequestException(
                        'MonCash RetrieveTransactionPayment response transaction_id did not match the requested transaction id.',
                        context: ResponseContext::redact($body),
                    );
                }

                if ($expectedField === 'reference' && $candidate->reference() !== $expectedValue) {
                    throw new MoncashRequestException(
                        'MonCash RetrieveOrderPayment response reference did not match the requested order id.',
                        context: ResponseContext::redact($body),
                    );
                }

                $response = $candidate;
            },
        );

        return $response ?? new TransactionResponse(
            payment: (array) ($data['payment'] ?? []),
            raw: $data,
        );
    }
}
