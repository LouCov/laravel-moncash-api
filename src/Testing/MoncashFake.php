<?php

namespace LouCov\LaravelMonCashApi\Testing;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LouCov\LaravelMonCashApi\Contracts\MoncashGateway;
use LouCov\LaravelMonCashApi\Exceptions\AuthenticationException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashConnectionException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Models\Order;
use LouCov\LaravelMonCashApi\Models\PaymentToken;
use LouCov\LaravelMonCashApi\Models\Receiver;
use LouCov\LaravelMonCashApi\Responses\PaymentResponse;
use LouCov\LaravelMonCashApi\Responses\TransactionResponse;
use LouCov\LaravelMonCashApi\Responses\TransferResponse;
use LouCov\LaravelMonCashApi\Responses\TransferStatusResponse;
use LouCov\LaravelMonCashApi\Responses\PrefundedBalanceResponse;
use LouCov\LaravelMonCashApi\Responses\CustomerStatusResponse;
use LouCov\LaravelMonCashApi\Support\Guard;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * In-memory MonCash gateway for tests. Obtain it with `MoncashApi::fake()`.
 *
 * Inputs are validated exactly like the real gateway (amount, order id...),
 * every call is recorded, and responses can be stubbed with a response
 * object, a Throwable (thrown) or a Closure (receiving the call arguments).
 */
final class MoncashFake implements MoncashGateway
{
    private const FAKE_REDIRECT = 'https://sandbox.moncashbutton.digicelgroup.com/Moncash-middleware/Payment/Redirect?token=';

    private PaymentResponse|Throwable|Closure|null $payment = null;

    private TransactionResponse|Throwable|Closure|null $transaction = null;

    /** @var array<string, TransactionResponse|Throwable|Closure> */
    private array $transactionsById = [];

    /** @var array<string, TransactionResponse|Throwable|Closure> */
    private array $transactionsByOrder = [];

    private TransferResponse|Throwable|Closure|null $transferResponse = null;

    /** @var list<array{method: string, args: array<string, mixed>}> */
    private array $recorded = [];

    /** @var array<string, TransferStatusResponse|Throwable|Closure> */
    private array $transferStatuses = [];

    private PrefundedBalanceResponse|Throwable|Closure|null $balanceResponse = null;

    /** @var array<string, CustomerStatusResponse|Throwable|Closure> */
    private array $customerStatuses = [];

    public function fakeTransferStatus(string $reference, TransferStatusResponse|Throwable|Closure $response): self
    {
        $this->transferStatuses[$reference] = $response;

        return $this;
    }

    public function fakeBalance(PrefundedBalanceResponse|Throwable|Closure $response): self
    {
        $this->balanceResponse = $response;

        return $this;
    }

    public function fakeCustomerStatus(string $account, CustomerStatusResponse|Throwable|Closure $response): self
    {
        Guard::phoneNumber($account, 'Customer account');
        $this->customerStatuses[Guard::normalizePhone($account)] = $response;

        return $this;
    }

    // ---------------------------------------------------------------------
    // Stubbing
    // ---------------------------------------------------------------------

    public function fakePayment(PaymentResponse|Throwable|Closure $response): self
    {
        $this->payment = $response;

        return $this;
    }

    /**
     * Default response for every lookup (by transaction id or order id).
     */
    public function fakeTransaction(TransactionResponse|Throwable|Closure $response): self
    {
        $this->transaction = $response;

        return $this;
    }

    public function fakeTransactionById(string $transactionId, TransactionResponse|Throwable|Closure $response): self
    {
        $this->transactionsById[$transactionId] = $response;

        return $this;
    }

    public function fakeTransactionByOrderId(string $orderId, TransactionResponse|Throwable|Closure $response): self
    {
        $this->transactionsByOrder[$orderId] = $response;

        return $this;
    }

    public function fakeTransfer(TransferResponse|Throwable|Closure $response): self
    {
        $this->transferResponse = $response;

        return $this;
    }

    // ---------------------------------------------------------------------
    // MoncashGateway
    // ---------------------------------------------------------------------

    public function payment(mixed $amount, string $orderId): PaymentResponse
    {
        $order = Order::fromAmount($amount, $orderId);
        $this->record('payment', ['amount' => $order->amount, 'orderId' => $order->orderId]);

        try {
            return $this->resolve($this->payment, [$order->amount, $order->orderId], fn () => self::paymentResponse());
        } catch (MoncashException $e) {
            throw self::enrichSimulatedWriteException($e);
        }
    }

    public function paymentDetailsByTransactionId(string $transactionId): TransactionResponse
    {
        Guard::identifier($transactionId, 'Transaction id');
        $this->record('paymentDetailsByTransactionId', ['transactionId' => $transactionId]);

        return $this->resolve(
            $this->transactionsById[$transactionId] ?? $this->transaction,
            [$transactionId],
            fn () => throw self::notFound(),
        );
    }

    /**
     * Back-compat alias of paymentDetailsByTransactionId().
     *
     * @deprecated Use paymentDetailsByTransactionId() instead.
     */
    public function paymentDetailsByTransationId(string $transactionId): TransactionResponse
    {
        return $this->paymentDetailsByTransactionId($transactionId);
    }

    public function paymentDetailsByOrderId(string $orderId): TransactionResponse
    {
        Guard::identifier($orderId, 'Order id');
        $this->record('paymentDetailsByOrderId', ['orderId' => $orderId]);

        return $this->resolve(
            $this->transactionsByOrder[$orderId] ?? $this->transaction,
            [$orderId],
            fn () => throw self::notFound(),
        );
    }

    public function transfer(
        mixed $amount,
        string $receiver,
        string $desc = '',
        ?string $reference = null,
    ): TransferResponse {
        $dto = Receiver::fromAmount($amount, $receiver, $desc, $reference);
        $this->record('transfer', [
            'amount'    => $dto->amount,
            'receiver'  => $dto->receiver,
            'desc'      => $dto->desc,
            'reference' => $dto->reference,
        ]);

        try {
            return $this->resolve(
                $this->transferResponse,
                [$dto->amount, $dto->receiver, $dto->desc, $dto->reference],
                fn () => self::transferResponse($dto->amount, $dto->receiver, reference: $dto->reference),
            );
        } catch (MoncashException $e) {
            throw self::enrichSimulatedWriteException($e, ['transfer_reference' => $dto->reference]);
        }
    }

    public function transferStatus(string $reference): TransferStatusResponse
    {
        Guard::identifier($reference, 'Transfer reference', Receiver::REFERENCE_MAX_LENGTH);
        $this->record('transferStatus', ['reference' => $reference]);

        return $this->resolve(
            $this->transferStatuses[$reference] ?? null,
            [$reference],
            fn () => throw self::notFound('Transfer not found'),
        );
    }

    public function prefundedBalance(): PrefundedBalanceResponse
    {
        $this->record('prefundedBalance', []);

        return $this->resolve(
            $this->balanceResponse,
            [],
            fn () => self::prefundedBalanceResponse(),
        );
    }

    public function customerStatus(string $account): CustomerStatusResponse
    {
        Guard::phoneNumber($account, 'Customer account');
        $this->record('customerStatus', ['account' => $account]);

        return $this->resolve(
            $this->customerStatuses[Guard::normalizePhone($account)] ?? null,
            [$account],
            fn () => new CustomerStatusResponse(null, [], []),
        );
    }

    // ---------------------------------------------------------------------
    // Response factories
    // ---------------------------------------------------------------------

    public static function paymentResponse(?string $token = null, int $ttlSeconds = 600): PaymentResponse
    {
        $token ??= 'fake-' . Str::random(32);
        $now = Carbon::now();

        $paymentToken = new PaymentToken(
            token: $token,
            created: $now->format('Y-m-d H:i:s:v'),
            expired: $now->copy()->addSeconds($ttlSeconds)->format('Y-m-d H:i:s:v'),
            receivedAt: $now,
        );

        $raw = [
            'mode'          => 'sandbox',
            'path'          => '/Api/v1/CreatePayment',
            'payment_token' => $paymentToken->toArray(),
            'timestamp'     => $now->getTimestampMs(),
            'status'        => 202,
        ];

        return new PaymentResponse(
            redirectUrl: self::FAKE_REDIRECT . rawurlencode($token),
            paymentToken: $paymentToken,
            mode: 'sandbox',
            path: '/Api/v1/CreatePayment',
            timestamp: $now->getTimestampMs(),
            raw: $raw,
        );
    }

    public static function transactionResponse(
        string $reference,
        int $cost,
        ?string $transactionId = null,
        string $message = TransactionResponse::SUCCESS_MESSAGE,
        string $payer = '50937000000',
    ): TransactionResponse {
        $payment = [
            'reference'      => $reference,
            'transaction_id' => $transactionId ?? (string) random_int(1_000_000_000, 9_999_999_999),
            'cost'           => $cost,
            'message'        => $message,
            'payer'          => $payer,
        ];

        return new TransactionResponse(
            payment: $payment,
            raw: ['path' => '/Api/v1/RetrievePayment', 'payment' => $payment, 'timestamp' => Carbon::now()->getTimestampMs(), 'status' => 200],
        );
    }

    public static function transferResponse(
        int $amount,
        string $receiver,
        ?string $transactionId = null,
        ?string $reference = null,
    ): TransferResponse {
        $transfer = [
            'transaction_id' => $transactionId ?? (string) random_int(1_000_000_000, 9_999_999_999),
            'amount'         => $amount,
            'receiver'       => $receiver,
            'message'        => TransferResponse::SUCCESS_MESSAGE,
        ];

        if ($reference !== null) {
            $transfer['reference'] = $reference;
        }

        return new TransferResponse(
            transfer: $transfer,
            raw: ['path' => '/Api/v1/Transfert', 'transfer' => $transfer, 'timestamp' => Carbon::now()->getTimestampMs(), 'status' => 200],
            sentReference: $reference,
        );
    }

    public static function transferStatusResponse(string $status = 'successful'): TransferStatusResponse
    {
        return new TransferStatusResponse(
            status: $status,
            raw: [
                'path'        => '/Api/v1/PrefundedTransactionStatus',
                'transStatus' => $status,
                'timestamp'   => Carbon::now()->getTimestampMs(),
                'status'      => 200,
            ],
        );
    }

    public static function prefundedBalanceResponse(
        float|int $balance = 0.0,
        string $message = 'successful',
    ): PrefundedBalanceResponse {
        $payload = [
            'balance' => (float) $balance,
            'message' => $message,
        ];

        return new PrefundedBalanceResponse(
            balance: $payload,
            raw: [
                'path'      => '/Api/v1/PrefundedBalance',
                'balance'   => $payload,
                'timestamp' => Carbon::now()->getTimestampMs(),
                'status'    => 200,
            ],
        );
    }

    /**
     * @param list<string> $statuses
     */
    public static function customerStatusResponse(
        ?string $type = 'fullykyc',
        array $statuses = ['registered', 'active'],
    ): CustomerStatusResponse {
        $details = [
            'type'   => $type,
            'status' => $statuses,
        ];

        return new CustomerStatusResponse(
            type: $type,
            statuses: $statuses,
            raw: [
                'path'           => '/Api/v1/CustomerStatus',
                'customerStatus' => $details,
                'timestamp'      => Carbon::now()->getTimestampMs(),
                'status'         => 200,
            ],
        );
    }

    /**
     * Exception matching what the real gateway returns for an unknown
     * order, transaction or transfer (HTTP 404).
     */
    public static function notFound(string $message = 'Payment not found'): MoncashRequestException
    {
        return new MoncashRequestException(
            'MonCash request failed with HTTP status 404.',
            code: 404,
            context: ['status' => 404, 'error' => 'Not Found', 'message' => $message],
        );
    }

    // ---------------------------------------------------------------------
    // Assertions
    // ---------------------------------------------------------------------

    /**
     * @param (Closure(int $amount, string $orderId): bool)|null $callback
     */
    public function assertPaymentCreated(?Closure $callback = null): void
    {
        Assert::assertNotEmpty(
            $this->matching('payment', $callback),
            'The expected MonCash payment was not created.',
        );
    }

    public function assertPaymentCreatedFor(int $amount, string $orderId): void
    {
        $this->assertPaymentCreated(fn (int $a, string $o): bool => $a === $amount && $o === $orderId);
    }

    public function assertPaymentNotCreated(): void
    {
        Assert::assertEmpty($this->recorded('payment'), 'An unexpected MonCash payment was created.');
    }

    public function assertPaymentCount(int $count): void
    {
        Assert::assertCount($count, $this->recorded('payment'), "Expected $count MonCash payment(s).");
    }

    public function assertTransactionLookedUp(?string $transactionId = null): void
    {
        Assert::assertNotEmpty(
            $this->matching('paymentDetailsByTransactionId', $transactionId === null ? null : fn (string $id): bool => $id === $transactionId),
            'The expected MonCash transaction lookup was not performed.',
        );
    }

    public function assertOrderLookedUp(?string $orderId = null): void
    {
        Assert::assertNotEmpty(
            $this->matching('paymentDetailsByOrderId', $orderId === null ? null : fn (string $id): bool => $id === $orderId),
            'The expected MonCash order lookup was not performed.',
        );
    }

    /**
     * @param (Closure(int $amount, string $receiver, string $desc, string $reference): bool)|null $callback
     */
    public function assertTransferSent(?Closure $callback = null): void
    {
        Assert::assertNotEmpty(
            $this->matching('transfer', $callback),
            'The expected MonCash transfer was not sent.',
        );
    }

    public function assertTransferStatusChecked(?string $reference = null): void
    {
        Assert::assertNotEmpty(
            $this->matching('transferStatus', $reference === null ? null : fn (string $ref): bool => $ref === $reference),
            'The expected MonCash transfer status check was not performed.',
        );
    }

    public function assertPrefundedBalanceChecked(): void
    {
        Assert::assertNotEmpty($this->recorded('prefundedBalance'), 'The MonCash prefunded balance was not checked.');
    }

    public function assertCustomerStatusChecked(?string $account = null): void
    {
        $normalizedExpected = $account === null ? null : Guard::normalizePhone($account);

        Assert::assertNotEmpty(
            $this->matching(
                'customerStatus',
                $account === null
                    ? null
                    : fn (string $number): bool => $number === $account || Guard::normalizePhone($number) === $normalizedExpected,
            ),
            'The expected MonCash customer status check was not performed.',
        );
    }

    public function assertNothingSent(): void
    {
        $methods = array_column($this->recorded, 'method');

        Assert::assertEmpty($this->recorded, 'Unexpected MonCash calls were made: ' . json_encode($methods));
    }

    /**
     * @return list<array{method: string, args: array<string, mixed>}>
     */
    public function recorded(?string $method = null): array
    {
        return $method === null
            ? $this->recorded
            : array_values(array_filter($this->recorded, fn (array $call): bool => $call['method'] === $method));
    }

    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $args
     */
    private function record(string $method, array $args): void
    {
        $this->recorded[] = ['method' => $method, 'args' => $args];
    }

    /**
     * @return list<array{method: string, args: array<string, mixed>}>
     */
    private function matching(string $method, ?Closure $callback): array
    {
        return array_values(array_filter(
            $this->recorded($method),
            fn (array $call): bool => $callback === null || (bool) $callback(...array_values($call['args'])),
        ));
    }

    /**
     * @template T
     * @param  array<int, mixed> $args
     * @param  Closure(): T      $default
     * @return T
     */
    private function resolve(mixed $stub, array $args, Closure $default): mixed
    {
        if ($stub instanceof Throwable) {
            throw $stub;
        }

        if ($stub instanceof Closure) {
            $result = $stub(...$args);

            if ($result instanceof Throwable) {
                throw $result;
            }

            return $result;
        }

        return $stub ?? $default();
    }

    /**
     * Produce a fresh exception instance per simulated write call so reusing a
     * single stubbed exception across multiple `transfer()` or `payment()`
     * calls never mutates previously caught exceptions.
     *
     * @param array<string, mixed> $extraContext
     */
    private static function enrichSimulatedWriteException(MoncashException $e, array $extraContext = []): MoncashException
    {
        $context = $extraContext + $e->context();

        $copy = match (true) {
            $e instanceof MoncashConnectionException => new MoncashConnectionException(
                $e->getMessage(),
                (int) $e->getCode(),
                $e->getPrevious(),
                $context,
                retryable: false,
            ),
            $e instanceof AuthenticationException => new AuthenticationException(
                $e->getMessage(),
                (int) $e->getCode(),
                $e->getPrevious(),
                $context,
            ),
            $e instanceof MoncashRequestException => new MoncashRequestException(
                $e->getMessage(),
                (int) $e->getCode(),
                $e->getPrevious(),
                $context,
            ),
            default => new MoncashException(
                $e->getMessage(),
                (int) $e->getCode(),
                $e->getPrevious(),
                $context,
            ),
        };

        return $copy->markNonRetryable();
    }
}
