<?php

namespace LouCov\LaravelMonCashApi\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use LouCov\LaravelMonCashApi\Events\MoncashAccessTokenIssued;
use LouCov\LaravelMonCashApi\Events\MoncashRequestFailed;
use LouCov\LaravelMonCashApi\Events\MoncashRequestSucceeded;
use LouCov\LaravelMonCashApi\Exceptions\AuthenticationException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Facades\MoncashApi;
use LouCov\LaravelMonCashApi\Tests\TestCase;

final class AuthenticationAndClientTest extends TestCase
{
    public function test_access_token_is_cached_using_expires_in_minus_buffer(): void
    {
        Event::fake([
            MoncashAccessTokenIssued::class,
            MoncashRequestSucceeded::class,
        ]);

        Carbon::setTestNow('2026-12-29 12:00:00');

        $oauthCalls = 0;

        Http::fake([
            '*/Api/oauth/token' => function () use (&$oauthCalls) {
                $oauthCalls++;

                return Http::response([
                    'access_token' => "token-{$oauthCalls}",
                    'token_type'   => 'bearer',
                    'expires_in'   => 59,
                ], 200);
            },
            '*/Api/v1/RetrieveOrderPayment' => Http::response([
                'payment' => [
                    'reference'      => 'ORD-1',
                    'transaction_id' => '111',
                    'cost'           => 1000,
                    'message'        => 'successful',
                ],
            ], 200),
        ]);

        // Two calls within the 49s cache window (59 - 10s buffer) share token-1.
        MoncashApi::paymentDetailsByOrderId('ORD-1');
        Carbon::setTestNow('2026-12-29 12:00:30');
        MoncashApi::paymentDetailsByOrderId('ORD-1');
        self::assertSame(1, $oauthCalls);

        // After 50 seconds, the cached token has expired and token-2 is fetched.
        Carbon::setTestNow('2026-12-29 12:00:51');
        MoncashApi::paymentDetailsByOrderId('ORD-1');
        self::assertSame(2, $oauthCalls);

        Event::assertDispatchedTimes(MoncashAccessTokenIssued::class, 2);
        Event::assertDispatched(MoncashAccessTokenIssued::class, fn (MoncashAccessTokenIssued $e): bool => $e->expiresIn === 59 && $e->cachedForSeconds === 49);

        Carbon::setTestNow();
    }

    public function test_revoked_cached_token_is_forgotten_and_refreshed_on_401(): void
    {
        $oauthCalls = 0;
        $paymentTokensSeen = [];

        Http::fake([
            '*/Api/oauth/token' => function () use (&$oauthCalls) {
                $oauthCalls++;

                return Http::response([
                    'access_token' => "tok-{$oauthCalls}",
                    'expires_in'   => 59,
                ], 200);
            },
            '*/Api/v1/CreatePayment' => function (Request $request) use (&$paymentTokensSeen) {
                $paymentTokensSeen[] = $request->header('Authorization')[0] ?? '';

                if (count($paymentTokensSeen) === 1) {
                    return Http::response(['error' => 'invalid_token'], 401);
                }

                return Http::response([
                    'mode' => 'sandbox',
                    'path' => '/Api/v1/CreatePayment',
                    'payment_token' => [
                        'token'   => 'pay-tok-ok',
                        'created' => '2026-12-29 12:00:00:000',
                        'expired' => '2026-12-29 12:10:00:000',
                    ],
                    'timestamp' => 1700000000,
                ], 202);
            },
        ]);

        $response = MoncashApi::payment(1500, 'ORD-401');

        self::assertSame('pay-tok-ok', $response->token());
        self::assertSame(2, $oauthCalls);
        self::assertSame(['Bearer tok-1', 'Bearer tok-2'], $paymentTokensSeen);
    }

    public function test_retries_only_transient_errors_on_idempotent_endpoints(): void
    {
        $lookupCalls = 0;
        $notFoundCalls = 0;
        $createCalls = 0;
        $transferCalls = 0;

        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 59], 200),
            '*/Api/v1/RetrieveTransactionPayment' => function () use (&$lookupCalls) {
                $lookupCalls++;

                return $lookupCalls < 3
                    ? Http::response('Service Unavailable', 503)
                    : Http::response(['payment' => ['transaction_id' => 'TX-1', 'reference' => 'ORD-1', 'cost' => 500, 'message' => 'successful']], 200);
            },
            '*/Api/v1/RetrieveOrderPayment' => function () use (&$notFoundCalls) {
                $notFoundCalls++;

                return Http::response(['status' => 404, 'message' => 'Not found'], 404);
            },
            '*/Api/v1/CreatePayment' => function () use (&$createCalls) {
                $createCalls++;

                return Http::response('Gateway Timeout', 504);
            },
            '*/Api/v1/Transfert' => function () use (&$transferCalls) {
                $transferCalls++;

                return Http::response('Bad Gateway', 502);
            },
        ]);

        // 1) Idempotent lookup retries twice (3 attempts total) and recovers on attempt 3.
        $tx = MoncashApi::paymentDetailsByTransactionId('TX-1');
        self::assertTrue($tx->matches('ORD-1', 500, 'TX-1'));
        self::assertSame(3, $lookupCalls);

        // 2) Deterministic 404 on idempotent lookup is NEVER retried.
        try {
            MoncashApi::paymentDetailsByOrderId('ORD-MISSING');
            self::fail('Expected MoncashRequestException on 404.');
        } catch (MoncashRequestException $e) {
            self::assertTrue($e->isNotFound());
            self::assertSame(1, $notFoundCalls);
        }

        // 3) Non-idempotent CreatePayment is NEVER retried automatically.
        try {
            MoncashApi::payment(1000, 'ORD-NO-RETRY');
            self::fail('Expected MoncashRequestException on 504.');
        } catch (MoncashRequestException $e) {
            self::assertTrue($e->isRetryable());
            self::assertSame(1, $createCalls);
        }

        // 4) Non-idempotent Transfert is NEVER retried automatically (prevents double payout).
        try {
            MoncashApi::transfer(1000, '50937000000', 'Payout');
            self::fail('Expected MoncashRequestException on 502.');
        } catch (MoncashRequestException $e) {
            self::assertTrue($e->isRetryable());
            self::assertSame(1, $transferCalls);
        }
    }

    public function test_html_500_outage_on_oauth_preserves_sanitized_diagnostic_and_emits_failure_event(): void
    {
        Event::fake([MoncashRequestFailed::class]);
        config()->set('moncash.http.retries', 0);

        Http::fake([
            '*/Api/oauth/token' => Http::response(
                '<!doctype html><html><body><h1>HTTP Status 500 – Internal Server Error</h1><p>AnnotationConfigServletWebServerApplicationContext has been closed already</p></body></html>',
                500,
                ['Content-Type' => 'text/html;charset=utf-8'],
            ),
        ]);

        try {
            MoncashApi::payment(1000, 'ORD-500');
            self::fail('Expected AuthenticationException.');
        } catch (AuthenticationException $e) {
            self::assertSame(500, $e->statusCode());
            self::assertTrue($e->isRetryable());
            self::assertStringContainsString(
                'AnnotationConfigServletWebServerApplicationContext has been closed already',
                (string) ($e->context()['body_excerpt'] ?? ''),
            );
        }

        Event::assertDispatched(MoncashRequestFailed::class, fn (MoncashRequestFailed $e): bool => $e->endpoint === 'oauth' && $e->status === 500);
    }

    public function test_unexpected_302_redirect_is_not_followed_and_throws_clean_exception(): void
    {
        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 59], 200),
            '*/Api/v1/RetrieveOrderPayment' => Http::response('', 302, ['Location' => 'https://example.com/maintenance']),
        ]);

        $this->expectException(MoncashRequestException::class);
        MoncashApi::paymentDetailsByOrderId('ORD-302');
    }
}
