<?php

namespace LouCov\LaravelMonCashApi;

use LouCov\LaravelMonCashApi\Contracts\MoncashGateway;
use LouCov\LaravelMonCashApi\Models\Order;
use LouCov\LaravelMonCashApi\Models\Receiver;
use LouCov\LaravelMonCashApi\Responses\PaymentResponse;
use LouCov\LaravelMonCashApi\Responses\TransactionResponse;
use LouCov\LaravelMonCashApi\Responses\TransferResponse;
use LouCov\LaravelMonCashApi\Services\PaymentService;
use LouCov\LaravelMonCashApi\Services\TransactionService;
use LouCov\LaravelMonCashApi\Services\TransferService;

/**
 * Public entry point for the MonCash package.
 *
 * Prefer resolving the MoncashGateway contract from the Laravel container
 * (constructor injection) or using the `MoncashApi` facade. In tests, call
 * `MoncashApi::fake()` to replace both with an in-memory fake.
 *
 * @see \LouCov\LaravelMonCashApi\Facades\MoncashApi
 * @see \LouCov\LaravelMonCashApi\Testing\MoncashFake
 */
final class MoncashApi implements MoncashGateway
{
    public function __construct(
        private readonly PaymentService $payments,
        private readonly TransferService $transfers,
        private readonly TransactionService $transactions,
    ) {
    }

    /**
     * Create a new payment request and return the hosted-page redirect URL.
     *
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function payment(int $amount, string $orderId): PaymentResponse
    {
        return $this->payments->create(new Order($amount, $orderId));
    }

    /**
     * Retrieve payment details from MonCash by transaction id.
     *
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function paymentDetailsByTransactionId(string $transactionId): TransactionResponse
    {
        return $this->transactions->findByTransactionId($transactionId);
    }

    /**
     * Retrieve payment details from MonCash by order id.
     *
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function paymentDetailsByOrderId(string $orderId): TransactionResponse
    {
        return $this->transactions->findByOrderId($orderId);
    }

    /**
     * Send money from the business wallet to a MonCash account.
     *
     * Never retried automatically: on a timeout, check the outcome before
     * sending again to avoid a double transfer.
     *
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function transfer(int $amount, string $receiver, string $desc = ''): TransferResponse
    {
        return $this->transfers->send(new Receiver($amount, $receiver, $desc));
    }

    /**
     * Back-compat alias of paymentDetailsByTransactionId().
     *
     * @deprecated Use paymentDetailsByTransactionId() instead.
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function paymentDetailsByTransationId(string $transactionId): TransactionResponse
    {
        return $this->paymentDetailsByTransactionId($transactionId);
    }
}
