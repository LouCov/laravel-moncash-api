<?php

namespace LouCov\LaravelMonCashApi\Testing;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LouCov\LaravelMonCashApi\Contracts\MoncashGateway;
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

    /** @var array<string, TransferStatusResponse|Throwable> */
    private array $transferStatuses = [];

    private ?PrefundedBalanceResponse $balanceResponse = null;

    /** @var array<string, CustomerStatusResponse> */
    private array $customerStatuses = [];

    public function fakeTransferStatus(string $reference, TransferStatusResponse $response): self
    {
        $this->transferStatuses[$reference] = $response;

        return $this;
    }

    public function fakeBalance(PrefundedBalanceResponse $response): self
    {
        $this->balanceResponse = $response;

        return $this;
    }

    public function fakeCustomerStatus(string $account, CustomerStatusResponse $response): self
    {
        $this->customerStatuses[$account] = $response;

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

        return $this->resolve($this->payment, [$order->amount, $order->orderId], fn () => self::paymentResponse());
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

        return $this->resolve(
            $this->transferResponse,
            [$dto->amount, $dto->receiver, $dto->desc, $dto->reference],
            fn () => self::transferResponse($dto->amount, $dto->receiver, reference: $dto->reference),
        );
    }

    public function transferStatus(string $reference): TransferStatusResponse
    {
        Guard::identifier($reference, 'Transfer reference');

        return $this->transferStatuses[$reference] ?? new TransferStatusResponse('not found', ['transStatus' => 'not found']);
    }

    public function prefundedBalance(): PrefundedBalanceResponse
    {
        return $this->balanceResponse ?? new PrefundedBalanceResponse(['balance' => 0.0, 'message' => 'successful'], []);
    }

    public function customerStatus(string $account): CustomerStatusResponse
    {
        Guard::phoneNumber($account, 'Customer account');
        return $this->customerStatuses[$account] ?? new CustomerStatusResponse(null, [], []);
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

    /**
     * Exception matching what the real gateway returns for an unknown
     * order / transaction (HTTP 404).
     */
    public static function notFound(): MoncashRequestException
    {
        return new MoncashRequestException(
            'MonCash request failed with HTTP status 404.',
            code: 404,
            context: ['status' => 404, 'error' => 'Not Found', 'message' => 'Payment not found'],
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

    public function assertNothingSent(): void
    {
        Assert::assertEmpty($this->recorded, 'Unexpected MonCash calls were made: ' . json_encode(array_column($this->recorded, 'method')));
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
}
