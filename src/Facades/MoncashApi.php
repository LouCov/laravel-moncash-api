<?php

namespace LouCov\LaravelMonCashApi\Facades;

use Illuminate\Support\Facades\Facade;
use LouCov\LaravelMonCashApi\Contracts\MoncashGateway;
use LouCov\LaravelMonCashApi\MoncashApi as MoncashApiService;
use LouCov\LaravelMonCashApi\Responses\PaymentResponse;
use LouCov\LaravelMonCashApi\Responses\TransactionResponse;
use LouCov\LaravelMonCashApi\Responses\TransferResponse;
use LouCov\LaravelMonCashApi\Responses\TransferStatusResponse;
use LouCov\LaravelMonCashApi\Responses\PrefundedBalanceResponse;
use LouCov\LaravelMonCashApi\Responses\CustomerStatusResponse;
use LouCov\LaravelMonCashApi\Responses\TransferStatusResponse;
use LouCov\LaravelMonCashApi\Responses\PrefundedBalanceResponse;
use LouCov\LaravelMonCashApi\Responses\CustomerStatusResponse;
use LouCov\LaravelMonCashApi\Testing\MoncashFake;

/**
 * @method static PaymentResponse     payment(mixed $amount, string $orderId)
 * @method static TransactionResponse paymentDetailsByTransactionId(string $transactionId)
 * @method static TransactionResponse paymentDetailsByOrderId(string $orderId)
 * @method static TransferStatusResponse transferStatus(string $reference)
 * @method static PrefundedBalanceResponse prefundedBalance()
 * @method static CustomerStatusResponse customerStatus(string $account)
 * @method static TransferResponse    transfer(mixed $amount, string $receiver, string $desc = '', ?string $reference = null)
 * @method static TransferStatusResponse transferStatus(string $reference)
 * @method static PrefundedBalanceResponse prefundedBalance()
 * @method static CustomerStatusResponse customerStatus(string $account)
 *
 * @see MoncashApiService
 * @see MoncashFake
 */
class MoncashApi extends Facade
{
    /**
     * Replace the MonCash gateway with an in-memory fake (facade + the
     * MoncashGateway contract) and return it for configuration/assertions.
     */
    public static function fake(): MoncashFake
    {
        $fake = new MoncashFake();

        static::swap($fake);
        static::$app?->instance(MoncashGateway::class, $fake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return 'moncash';
    }
}
