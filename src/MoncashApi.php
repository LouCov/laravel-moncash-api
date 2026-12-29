<?php

namespace LouCov\LaravelMonCashApi;

use LouCov\LaravelMonCashApi\Contracts\MoncashGateway;
use LouCov\LaravelMonCashApi\Models\Order;
use LouCov\LaravelMonCashApi\Models\Receiver;
use LouCov\LaravelMonCashApi\Responses\PaymentResponse;
use LouCov\LaravelMonCashApi\Responses\TransactionResponse;
use LouCov\LaravelMonCashApi\Responses\TransferResponse;
use LouCov\LaravelMonCashApi\Responses\TransferStatusResponse;
use LouCov\LaravelMonCashApi\Responses\PrefundedBalanceResponse;
use LouCov\LaravelMonCashApi\Responses\CustomerStatusResponse;
use LouCov\LaravelMonCashApi\Services\PaymentService;
use LouCov\LaravelMonCashApi\Services\PrefundedService;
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
        private readonly PrefundedService $prefunded,
    ) {
    }

    /**
     * Create a new payment request and return the hosted-page redirect URL.
     *
     * Fractional amounts are rejected even when called from files without
     * `strict_types=1`.
     *
     * @throws \InvalidArgumentException
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function payment(mixed $amount, string $orderId): PaymentResponse
    {
        return $this->payments->create(Order::fromAmount($amount, $orderId));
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
     * Never retried automatically: on a timeout, check the outcome using the
     * transfer `reference` before sending again to avoid a double transfer.
     *
     * @throws \InvalidArgumentException
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function transfer(
        mixed $amount,
        string $receiver,
        string $desc = '',
        ?string $reference = null,
    ): TransferResponse {
        return $this->transfers->send(Receiver::fromAmount($amount, $receiver, $desc, $reference));
    }

    /**
     * Check the execution status of a prefunded transfer by reference.
     *
     * @throws \InvalidArgumentException
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function transferStatus(string $reference): TransferStatusResponse
    {
        return $this->prefunded->transferStatus($reference);
    }

    /**
     * Retrieve the current prefunded business wallet balance.
     *
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function prefundedBalance(): PrefundedBalanceResponse
    {
        return $this->prefunded->balance();
    }

    /**
     * Retrieve the registration, activity, and KYC status of a customer account.
     *
     * @throws \InvalidArgumentException
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function customerStatus(string $account): CustomerStatusResponse
    {
        return $this->prefunded->customerStatus($account);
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
