<?php

namespace LouCov\LaravelMonCashApi\Services;

use LouCov\LaravelMonCashApi\Http\MoncashClient;
use LouCov\LaravelMonCashApi\Responses\TransactionResponse;
use LouCov\LaravelMonCashApi\Support\Guard;

/**
 * Retrieves payment/transaction details from the MonCash gateway.
 *
 * Identifiers are validated (non-empty, bounded length, no control
 * characters) because they frequently come from unauthenticated callback
 * query strings.
 */
class TransactionService
{
    public function __construct(private readonly MoncashClient $client)
    {
    }

    public function findByTransactionId(string $transactionId): TransactionResponse
    {
        Guard::identifier($transactionId, 'Transaction id');

        return $this->fetch('retrieve_transaction', ['transactionId' => $transactionId]);
    }

    public function findByOrderId(string $orderId): TransactionResponse
    {
        Guard::identifier($orderId, 'Order id');

        return $this->fetch('retrieve_order', ['orderId' => $orderId]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function fetch(string $pathKey, array $payload): TransactionResponse
    {
        $data = $this->client->post($pathKey, $payload);

        return new TransactionResponse(
            payment: (array) ($data['payment'] ?? []),
            raw: $data,
        );
    }
}
