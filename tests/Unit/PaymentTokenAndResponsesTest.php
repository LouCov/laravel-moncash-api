<?php

namespace LouCov\LaravelMonCashApi\Tests\Unit;

use Carbon\Carbon;
use Illuminate\Http\Client\Response as ClientResponse;
use GuzzleHttp\Psr7\Response as Psr7Response;
use LouCov\LaravelMonCashApi\Exceptions\AuthenticationException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashConnectionException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Models\PaymentToken;
use LouCov\LaravelMonCashApi\Responses\TransactionResponse;
use LouCov\LaravelMonCashApi\Responses\TransferResponse;
use LouCov\LaravelMonCashApi\Support\ResponseContext;
use PHPUnit\Framework\TestCase;

final class PaymentTokenAndResponsesTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_payment_token_expiry_is_immune_to_gateway_timezone_offset(): void
    {
        // Application runs in UTC at 18:00, while MonCash returns naive
        // timestamps in America/Port-au-Prince (13:00 -> 13:10, i.e. 5h behind).
        // Without anchoring on receivedAt + ttlSeconds, the token would look
        // expired by nearly 5 hours immediately upon creation!
        $receivedAt = Carbon::parse('2026-12-29 18:00:00', 'UTC');
        Carbon::setTestNow($receivedAt);

        $token = PaymentToken::fromArray([
            'token'   => 'tok_123',
            'created' => '2026-12-29 13:00:00:000',
            'expired' => '2026-12-29 13:10:00:000',
        ], $receivedAt);

        self::assertSame(600, $token->ttlSeconds());
        self::assertSame(600, $token->secondsUntilExpiry());
        self::assertFalse($token->isExpired());
        self::assertFalse($token->isExpired(60));

        Carbon::setTestNow($receivedAt->copy()->addSeconds(550));
        self::assertSame(50, $token->secondsUntilExpiry());
        self::assertFalse($token->isExpired());
        self::assertTrue($token->isExpired(60));

        Carbon::setTestNow($receivedAt->copy()->addSeconds(601));
        self::assertTrue($token->isExpired());
    }

    public function test_transaction_and_transfer_responses_verify_strictly(): void
    {
        $tx = new TransactionResponse(
            payment: [
                'reference'      => 'ORD-100',
                'transaction_id' => '987654321',
                'cost'           => 2500,
                'message'        => 'successful',
                'payer'          => '50937001122',
            ],
            raw: [],
        );

        self::assertTrue($tx->isSuccessful());
        self::assertTrue($tx->matches('ORD-100', 2500));
        self::assertTrue($tx->matches('ORD-100', 2500, '987654321'));
        self::assertFalse($tx->matches('ORD-100', 2500, '000000000'));
        self::assertFalse($tx->matches('ORD-999', 2500));
        self::assertFalse($tx->matches('ORD-100', 2499));

        // Fractional cost must never be truncated to 2500 and pass verification.
        $tampered = new TransactionResponse(
            payment: [
                'reference'      => 'ORD-100',
                'transaction_id' => '987654321',
                'cost'           => 2500.75,
                'message'        => 'successful',
            ],
            raw: [],
        );

        self::assertNull($tampered->cost());
        self::assertFalse($tampered->matches('ORD-100', 2500));

        $transfer = new TransferResponse(transfer: ['amount' => 500.5], raw: []);
        self::assertNull($transfer->amount());
    }

    public function test_response_context_extracts_html_excerpt_and_redacts_secrets(): void
    {
        $html = '<html><head><style>body{color:red}</style></head><body><h1>HTTP Status 500 – Internal Server Error</h1><p>ApplicationContext has been closed already</p></body></html>';
        $htmlResponse = new ClientResponse(new Psr7Response(500, ['Content-Type' => 'text/html;charset=utf-8'], $html));

        $ctx = ResponseContext::fromResponse($htmlResponse);

        self::assertSame(500, $ctx['http_status']);
        self::assertSame('text/html;charset=utf-8', $ctx['content_type']);
        self::assertStringContainsString('HTTP Status 500', (string) $ctx['body_excerpt']);
        self::assertStringContainsString('ApplicationContext has been closed already', (string) $ctx['body_excerpt']);
        self::assertStringNotContainsString('color:red', (string) $ctx['body_excerpt']);

        $jsonResponse = new ClientResponse(new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
            'access_token' => 'super-secret-jwt',
            'nested'       => ['secret_key' => 'shh', 'status' => 400],
        ], JSON_THROW_ON_ERROR)));

        $redacted = ResponseContext::fromResponse($jsonResponse);

        self::assertSame('[REDACTED]', $redacted['access_token']);
        self::assertSame('[REDACTED]', $redacted['nested']['secret_key']);
        self::assertSame(400, $redacted['nested']['status']);
    }

    public function test_exception_classification_helpers(): void
    {
        $outage = new MoncashRequestException('500', code: 500);
        self::assertSame(500, $outage->statusCode());
        self::assertTrue($outage->isRetryable());
        self::assertFalse($outage->isClientError());

        $notFound = new MoncashRequestException('404', code: 404);
        self::assertTrue($notFound->isNotFound());
        self::assertTrue($notFound->isClientError());
        self::assertFalse($notFound->isRetryable());

        $auth = new AuthenticationException('401', code: 401);
        self::assertTrue($auth->isAuthError());
        self::assertFalse($auth->isRetryable());

        $network = new MoncashConnectionException('timeout');
        self::assertNull($network->statusCode());
        self::assertTrue($network->isRetryable());
    }
}
