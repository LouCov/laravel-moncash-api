<?php

namespace LouCov\LaravelMonCashApi\Contracts;

use LouCov\LaravelMonCashApi\Responses\PaymentResponse;
use LouCov\LaravelMonCashApi\Responses\TransactionResponse;
use LouCov\LaravelMonCashApi\Responses\TransferResponse;
use LouCov\LaravelMonCashApi\Responses\TransferStatusResponse;
use LouCov\LaravelMonCashApi\Responses\PrefundedBalanceResponse;
use LouCov\LaravelMonCashApi\Responses\CustomerStatusResponse;
use LouCov\LaravelMonCashApi\Responses\TransferStatusResponse;
use LouCov\LaravelMonCashApi\Responses\PrefundedBalanceResponse;
use LouCov\LaravelMonCashApi\Responses\CustomerStatusResponse;

/**
 * Contract of the MonCash gateway. Type-hint this interface in your code to
 * be able to swap the real implementation with MoncashFake in tests.
 */
interface MoncashGateway
{
    /**
     * Create a new payment request and return the hosted-page redirect URL.
     *
     * @throws \InvalidArgumentException
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function payment(int $amount, string $orderId): PaymentResponse;

    /**
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function paymentDetailsByTransactionId(string $transactionId): TransactionResponse;

    /**
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function paymentDetailsByOrderId(string $orderId): TransactionResponse;

    public function transferStatus(string $reference): TransferStatusResponse;

    public function prefundedBalance(): PrefundedBalanceResponse;

    public function customerStatus(string $account): CustomerStatusResponse;

    public function transferStatus(string $reference): TransferStatusResponse;

    public function prefundedBalance(): PrefundedBalanceResponse;

    public function customerStatus(string $account): CustomerStatusResponse;

    /**
     * Send money from the business wallet to a MonCash account.
     *
     * @throws \InvalidArgumentException
     * @throws \LouCov\LaravelMonCashApi\Exceptions\MoncashException
     */
    public function transfer(int $amount, string $receiver, string $desc = ''): TransferResponse;
}
