<?php

namespace LouCov\LaravelMonCashApi\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LouCov\LaravelMonCashApi\Events\MoncashAccessTokenIssued;
use LouCov\LaravelMonCashApi\Events\MoncashRequestFailed;
use LouCov\LaravelMonCashApi\Events\MoncashRequestSucceeded;
use LouCov\LaravelMonCashApi\Exceptions\AuthenticationException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashConnectionException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Facades\MoncashApi;
use LouCov\LaravelMonCashApi\Tests\TestCase;

final class AuthenticationAndClientTest extends TestCase
{
    public function test_insecure_api_is_rejected_before_oauth_or_transfer(): void
    {
        config()->set('moncash.endpoints.sandbox.api', 'http://example.test/Api');
        Http::fake();

        try {
            MoncashApi::transfer(500, '50937000000', reference: 'REF-HTTPS');
            self::fail('Expected an invalid endpoint exception.');
        } catch (MoncashException $e) {
            self::assertStringContainsString('HTTPS', $e->getMessage());
            self::assertSame('REF-HTTPS', $e->transferReference());
            self::assertFalse($e->isRetryable());
        }

        Http::assertNothingSent();
    }

    public function test_mismatched_response_status_or_mode_fails_before_success_events(): void
    {
        Event::fake([MoncashRequestSucceeded::class, MoncashRequestFailed::class]);
        $payment = [
            'payment_token' => [
                'token' => 'private-token',
                'created' => '2026-12-29 12:00:00:000',
                'expired' => '2026-12-29 12:10:00:000',
            ],
        ];
        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 59]),
            '*/Api/v1/CreatePayment' => Http::sequence()
                ->push(['status' => 202, 'mode' => 'live'] + $payment, 202)
                ->push(['status' => 403] + $payment, 202)
                ->push(['status' => '202', 'mode' => 'SANDBOX'] + $payment, 202),
            '*/Api/v1/RetrieveOrderPayment' => Http::response([
                'status' => 404,
                'payment' => ['reference' => 'ORD-1', 'transaction_id' => 'TX-1', 'cost' => 500, 'message' => 'successful'],
            ]),
            '*/Api/v1/PrefundedBalance' => Http::response(['mode' => 'live', 'balance' => ['balance' => 500]]),
            '*/Api/v1/Transfert' => Http::response([
                'status' => 403,
                'transfer' => ['transaction_id' => 'TR-1', 'amount' => 500, 'receiver' => '50937000000', 'message' => 'successful'],
            ]),
        ]);

        foreach ([
            [fn () => MoncashApi::payment(500, 'ORD-1'), 202],
            [fn () => MoncashApi::payment(500, 'ORD-2'), 202],
            [fn () => MoncashApi::paymentDetailsByOrderId('ORD-1'), 200],
            [fn () => MoncashApi::prefundedBalance(), 200],
            [fn () => MoncashApi::transfer(500, '50937000000', reference: 'REF-1'), 200],
        ] as [$request, $httpStatus]) {
            try {
                $request();
                self::fail('Expected a contradictory response to be rejected.');
            } catch (MoncashRequestException $e) {
                self::assertSame($httpStatus, $e->statusCode());
                self::assertFalse($e->isRetryable());
                if ($httpStatus === 202) {
                    self::assertSame('[REDACTED]', $e->context()['payment_token']);
                }
            }
        }

        Event::assertNotDispatched(MoncashRequestSucceeded::class, fn ($event) => $event->endpoint !== 'oauth');
        Event::assertDispatchedTimes(MoncashRequestFailed::class, 5);
        Event::assertDispatched(MoncashRequestFailed::class, fn ($event) => $event->exception->transferReference() === 'REF-1');
        self::assertSame('private-token', MoncashApi::payment(500, 'ORD-3')->token());
    }

    public function test_padded_lookup_identifiers_are_rejected_before_http(): void
    {
        Http::fake();
        foreach ([
            fn () => MoncashApi::paymentDetailsByOrderId(' ORD-1'),
            fn () => MoncashApi::paymentDetailsByTransactionId('TX-1 '),
            fn () => MoncashApi::transferStatus(' REF-1'),
        ] as $lookup) {
            try {
                $lookup();
                self::fail('Expected a padded identifier to be rejected.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('whitespace', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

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

    public function test_two_401_responses_clear_the_second_rejected_token(): void
    {
        $tokens = 0;
        Http::fake([
            '*/Api/oauth/token' => function () use (&$tokens) {
                $tokens++;
                return Http::response(['access_token' => 'rejected-' . $tokens, 'expires_in' => 59], 200);
            },
            '*/Api/v1/RetrieveOrderPayment' => Http::response(['message' => 'Unauthorized'], 401),
        ]);

        try {
            MoncashApi::paymentDetailsByOrderId('ORD-401-TWICE');
            self::fail('Expected the second 401 to be returned.');
        } catch (MoncashRequestException $e) {
            self::assertSame(401, $e->statusCode());
        }

        $config = $this->app->make(\LouCov\LaravelMonCashApi\Support\Config::class);
        self::assertNull($this->app->make('cache')->store()->get($config->tokenCacheKey()));
        self::assertSame(2, $tokens);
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

        // 3) Non-idempotent CreatePayment is NEVER retried automatically AND
        //    reports isRetryable() === false just like Transfert.
        try {
            MoncashApi::payment(1000, 'ORD-NO-RETRY');
            self::fail('Expected MoncashRequestException on 504.');
        } catch (MoncashRequestException $e) {
            self::assertFalse($e->isRetryable());
            self::assertSame(504, $e->statusCode());
            self::assertSame(1, $createCalls);
        }

        // 4) Non-idempotent Transfert is NEVER retried automatically AND marks
        //    the exception non-retryable while preserving transferReference().
        try {
            MoncashApi::transfer(1000, '50937000000', 'Payout');
            self::fail('Expected MoncashRequestException on 502.');
        } catch (MoncashRequestException $e) {
            self::assertFalse($e->isRetryable());
            self::assertNotNull($e->transferReference());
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

    public function test_fractional_amounts_are_rejected_without_strict_types_and_make_no_http_calls(): void
    {
        Http::fake();

        foreach ([
            fn () => MoncashApi::payment(150.99, 'ORD-DEC-1'),
            fn () => MoncashApi::payment('150.99', 'ORD-DEC-2'),
            fn () => MoncashApi::payment(true, 'ORD-BOOL'),
            fn () => MoncashApi::transfer(150.99, '50937000000', 'Payout', 'REF-DEC-1'),
            fn () => MoncashApi::transfer('150.99', '50937000000', 'Payout', 'REF-DEC-2'),
            fn () => MoncashApi::transfer(true, '50937000000', 'Payout', 'REF-BOOL'),
        ] as $call) {
            try {
                $call();
                self::fail('Expected InvalidArgumentException for fractional HTG amount.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        Http::assertNothingSent();
    }

    public function test_transfer_sends_reference_in_payload_and_auto_generates_when_omitted(): void
    {
        $capturedPayloads = [];

        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 59], 200),
            '*/Api/v1/Transfert' => function (Request $request) use (&$capturedPayloads) {
                $capturedPayloads[] = $request->data();

                return Http::response([
                    'path' => '/Api/v1/Transfert',
                    'transfer' => [
                        'transaction_id' => 'TR-1001',
                        'amount'         => 500,
                        'receiver'       => '50937000000',
                        'message'        => 'successful',
                        'desc'           => 'Payout',
                        'reference'      => $request->data()['reference'] ?? null,
                    ],
                    'status' => 200,
                ], 200);
            },
        ]);

        $explicit = MoncashApi::transfer(500, '50937000000', 'Payout', 'REF-42');
        self::assertTrue($explicit->isSuccessful());
        self::assertSame('TR-1001', $explicit->transactionId());
        self::assertSame([
            'amount'    => 500,
            'receiver'  => '50937000000',
            'desc'      => 'Payout',
            'reference' => 'REF-42',
        ], $capturedPayloads[0]);

        $auto = MoncashApi::transfer(500, '50937000000', 'Payout');
        self::assertTrue($auto->isSuccessful());
        self::assertIsString($capturedPayloads[1]['reference'] ?? null);
        self::assertNotSame('', trim((string) $capturedPayloads[1]['reference']));
        self::assertSame($capturedPayloads[1]['reference'], $auto->reference());
    }

    public function test_transfer_rejects_incomplete_or_failed_http_200_responses(): void
    {
        Event::fake([MoncashRequestSucceeded::class, MoncashRequestFailed::class]);

        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 59], 200),
            '*/Api/v1/Transfert' => Http::sequence()
                ->push([], 200)
                ->push(['transfer' => ['transaction_id' => '', 'message' => 'successful', 'amount' => 500, 'receiver' => '50937000000']], 200)
                ->push(['transfer' => ['transaction_id' => 'TR-1', 'message' => 'failed', 'amount' => 500, 'receiver' => '50937000000']], 200)
                ->push(['transfer' => ['transaction_id' => 'TR-1', 'amount' => 400, 'receiver' => '50937000000', 'message' => 'successful']], 200)
                ->push(['transfer' => ['transaction_id' => 'TR-1', 'amount' => 500, 'receiver' => '50999999999', 'message' => 'successful']], 200)
                ->push(['transfer' => ['transaction_id' => 'TR-1', 'receiver' => '50937000000', 'message' => 'successful']], 200)
                ->push(['transfer' => ['transaction_id' => 'TR-1', 'amount' => 500, 'message' => 'successful']], 200)
                ->push(['transfer' => ['transaction_id' => 'TR-1', 'amount' => 500, 'receiver' => '50237000000', 'message' => 'successful']], 200)
                ->push(['transfer' => ['transaction_id' => 'TR-1', 'amount' => 500, 'receiver' => '50937000000', 'reference' => 'OTHER-REF', 'message' => 'successful']], 200),
        ]);

        for ($i = 1; $i <= 9; $i++) {
            try {
                MoncashApi::transfer(500, '50937000000', 'Payout', "REF-BAD-{$i}");
                self::fail("Expected MoncashRequestException for invalid transfer response #{$i}.");
            } catch (MoncashRequestException $e) {
                self::assertSame("REF-BAD-{$i}", $e->transferReference());
                self::assertSame(200, $e->statusCode());
                self::assertFalse($e->isRetryable());
            }
        }

        // Malformed HTTP 200 transfer responses must never emit MoncashRequestSucceeded for `transfer`.
        Event::assertNotDispatched(MoncashRequestSucceeded::class, fn (MoncashRequestSucceeded $e): bool => $e->endpoint === 'transfer');
        Event::assertDispatchedTimes(MoncashRequestFailed::class, 9);
    }

    public function test_malformed_http_200_payment_and_transaction_responses_are_rejected(): void
    {
        Event::fake([MoncashRequestSucceeded::class, MoncashRequestFailed::class]);

        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 59], 200),
            '*/Api/v1/CreatePayment' => Http::sequence()
                ->push(['payment_token' => ['token' => true]], 202)
                ->push(['payment_token' => ['token' => 'valid-token']], 202)
                ->push(['payment_token' => ['token' => 'valid-token', 'created' => 'invalid', 'expired' => 'invalid']], 202)
                ->push(['payment_token' => ['token' => 'valid-token', 'created' => '2026-12-29 12:00:00:000', 'expired' => '2026-12-29 12:00:00:000']], 202)
                ->push(['payment_token' => ['token' => 'valid-token', 'created' => '2026-12-29 12:10:00:000', 'expired' => '2026-12-29 12:00:00:000']], 202),
            '*/Api/v1/RetrieveOrderPayment' => Http::sequence()
                ->push([], 200)
                ->push(['payment' => []], 200)
                ->push(['payment' => ['reference' => 'ORD-OTHER', 'transaction_id' => 'TX-9', 'cost' => 500, 'message' => 'successful']], 200),
            '*/Api/v1/RetrieveTransactionPayment' => Http::response([
                'payment' => ['reference' => 'ORD-1', 'transaction_id' => 'TX-OTHER', 'cost' => 500, 'message' => 'successful'],
            ], 200),
        ]);

        for ($i = 1; $i <= 5; $i++) {
            try {
                MoncashApi::payment(500, "ORD-BAD-TOK-{$i}");
                self::fail("Expected MoncashRequestException for malformed payment token #{$i}.");
            } catch (MoncashRequestException $e) {
                self::assertSame(202, $e->statusCode());
                self::assertFalse($e->isRetryable());
            }
        }

        for ($i = 1; $i <= 3; $i++) {
            try {
                MoncashApi::paymentDetailsByOrderId("ORD-EMPTY-{$i}");
                self::fail("Expected MoncashRequestException for invalid retrieve order response #{$i}.");
            } catch (MoncashRequestException $e) {
                self::assertSame(200, $e->statusCode());
            }
        }

        try {
            MoncashApi::paymentDetailsByTransactionId('TX-WANTED');
            self::fail('Expected MoncashRequestException for mismatched transaction_id.');
        } catch (MoncashRequestException $e) {
            self::assertSame(200, $e->statusCode());
        }

        Event::assertNotDispatched(MoncashRequestSucceeded::class, fn (MoncashRequestSucceeded $e): bool => $e->endpoint !== 'oauth');
        Event::assertDispatchedTimes(MoncashRequestFailed::class, 9);
    }

    public function test_listener_exception_never_masks_completed_transfer(): void
    {
        Event::listen(MoncashRequestSucceeded::class, static function (MoncashRequestSucceeded $event): void {
            if ($event->endpoint === 'transfer') {
                throw new \RuntimeException('Logging backend unavailable');
            }
        });

        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 59], 200),
            '*/Api/v1/Transfert' => Http::response([
                'transfer' => [
                    'transaction_id' => 'TR-SAFE-1',
                    'amount'         => 500,
                    'receiver'       => '50937000000',
                    'message'        => 'successful',
                ],
                'status' => 200,
            ], 200),
        ]);

        $transfer = MoncashApi::transfer(500, '50937000000', 'Payout', 'REF-SAFE-1');
        self::assertTrue($transfer->isSuccessful());
        self::assertSame('TR-SAFE-1', $transfer->transactionId());
    }

    public function test_missing_endpoint_config_preserves_transfer_reference_and_non_retryable(): void
    {
        config()->set('moncash.endpoints.sandbox.api', '');

        try {
            MoncashApi::transfer(500, '50937000000', 'Payout', 'REF-CFG-ERR');
            self::fail('Expected MoncashException for missing endpoint.');
        } catch (MoncashException $e) {
            self::assertSame('REF-CFG-ERR', $e->transferReference());
            self::assertFalse($e->isRetryable());
        }
    }

    public function test_cache_store_failure_is_wrapped_in_authentication_exception(): void
    {
        config()->set('moncash.token_cache.enabled', true);
        config()->set('moncash.token_cache.store', 'nonexistent_store');

        try {
            MoncashApi::paymentDetailsByOrderId('ORD-CACHE-ERR');
            self::fail('Expected AuthenticationException for invalid cache store.');
        } catch (AuthenticationException $e) {
            self::assertStringContainsString('cache store', $e->getMessage());
        }
    }

    public function test_concurrent_401_does_not_evict_freshly_refreshed_token(): void
    {
        $auth = $this->app->make(\LouCov\LaravelMonCashApi\Authentication::class);
        $config = $this->app->make(\LouCov\LaravelMonCashApi\Support\Config::class);
        $store = $this->app->make('cache')->store();
        $cacheKey = $config->tokenCacheKey();

        // Capture encrypted envelopes produced by Authentication itself.
        Http::fake([
            '*/Api/oauth/token' => Http::sequence()
                ->push(['access_token' => 'stale-token-1', 'expires_in' => 59], 200)
                ->push(['access_token' => 'fresh-token-3', 'expires_in' => 59], 200)
                ->push(['access_token' => 'fresh-token-2', 'expires_in' => 59], 200),
        ]);

        self::assertSame('stale-token-1', $auth->getAccessToken());
        $encryptedStale1 = (string) $store->get($cacheKey);
        $auth->forgetAccessToken();

        self::assertSame('fresh-token-3', $auth->getAccessToken());
        $encryptedFresh3 = (string) $store->get($cacheKey);
        $auth->forgetAccessToken();

        self::assertSame('fresh-token-2', $auth->getAccessToken());
        $encryptedFresh2 = (string) $store->get($cacheKey);

        $auth->forgetAccessTokenIfMatches('stale-token-1');
        self::assertSame($encryptedFresh2, $store->get($cacheKey));

        $auth->forgetAccessTokenIfMatches('fresh-token-2');
        self::assertNull($store->get($cacheKey));

        // Simulate TOCTOU: another worker writes a new token right before this
        // worker enters the renewal lock to evict its stale token.
        $racingStore = new class($cacheKey, $encryptedFresh3) extends \Illuminate\Cache\ArrayStore {
            public function __construct(
                private readonly string $cacheKey,
                private readonly string $freshCiphertext,
            ) {
                parent::__construct();
            }

            public function lock($name, $seconds = 0, $owner = null): \Illuminate\Contracts\Cache\Lock
            {
                $store = $this;
                $cacheKey = $this->cacheKey;
                $freshCiphertext = $this->freshCiphertext;

                return new class($store, $cacheKey, $freshCiphertext) implements \Illuminate\Contracts\Cache\Lock {
                    public function __construct(
                        private readonly \Illuminate\Cache\ArrayStore $store,
                        private readonly string $cacheKey,
                        private readonly string $freshCiphertext,
                    ) {
                    }

                    public function get($callback = null)
                    {
                        $this->store->put($this->cacheKey, $this->freshCiphertext, 49);

                        return is_callable($callback) ? $callback() : true;
                    }

                    public function block($seconds, $callback = null)
                    {
                        $this->store->put($this->cacheKey, $this->freshCiphertext, 49);

                        return is_callable($callback) ? $callback() : true;
                    }

                    public function release(): bool { return true; }
                    public function owner(): string { return 'owner'; }
                    public function forceRelease(): void {}
                };
            }
        };
        $racingStore->put($cacheKey, $encryptedStale1, 49);

        $racingFactory = new class($racingStore) implements \Illuminate\Contracts\Cache\Factory {
            public function __construct(private readonly \Illuminate\Cache\ArrayStore $store) {}
            public function store($name = null): \Illuminate\Contracts\Cache\Repository
            {
                return new \Illuminate\Cache\Repository($this->store);
            }
        };

        $racingAuth = new \LouCov\LaravelMonCashApi\Authentication(
            $config,
            $this->app->make(\Illuminate\Http\Client\Factory::class),
            $racingFactory,
        );

        $racingAuth->forgetAccessTokenIfMatches('stale-token-1');
        self::assertSame($encryptedFresh3, $racingStore->get($cacheKey));
        self::assertSame('fresh-token-3', $racingAuth->getAccessToken());
    }

    public function test_401_lock_timeout_never_replays_rejected_token_and_never_clobbers_cache(): void
    {
        $config = $this->app->make(\LouCov\LaravelMonCashApi\Support\Config::class);
        $seedAuth = $this->app->make(\LouCov\LaravelMonCashApi\Authentication::class);
        $defaultStore = $this->app->make('cache')->store();
        $cacheKey = $config->tokenCacheKey();

        Http::fake([
            '*/Api/oauth/token' => Http::sequence()
                ->push(['access_token' => 'stale-token-1', 'expires_in' => 59], 200)
                ->push(['access_token' => 'fresh-token-timeout', 'expires_in' => 59], 200),
        ]);

        self::assertSame('stale-token-1', $seedAuth->getAccessToken());
        $encryptedStale1 = (string) $defaultStore->get($cacheKey);

        $timeoutStore = new class extends \Illuminate\Cache\ArrayStore {
            public function lock($name, $seconds = 0, $owner = null): \Illuminate\Contracts\Cache\Lock
            {
                return new class implements \Illuminate\Contracts\Cache\Lock {
                    public function get($callback = null)
                    {
                        return false;
                    }

                    public function block($seconds, $callback = null)
                    {
                        throw new \Illuminate\Contracts\Cache\LockTimeoutException('Lock timed out');
                    }

                    public function release(): bool { return true; }
                    public function owner(): string { return 'owner'; }
                    public function forceRelease(): void {}
                };
            }
        };

        $timeoutStore->put($cacheKey, $encryptedStale1, 49);

        $timeoutFactory = new class($timeoutStore) implements \Illuminate\Contracts\Cache\Factory {
            public function __construct(private readonly \Illuminate\Cache\ArrayStore $store) {}
            public function store($name = null): \Illuminate\Contracts\Cache\Repository
            {
                return new \Illuminate\Cache\Repository($this->store);
            }
        };

        $auth = new \LouCov\LaravelMonCashApi\Authentication(
            $config,
            $this->app->make(\Illuminate\Http\Client\Factory::class),
            $timeoutFactory,
        );

        $token = $auth->refreshAccessTokenIfMatches('stale-token-1');
        self::assertSame('fresh-token-timeout', $token);
        // Must not overwrite the cache entry outside the renewal lock.
        self::assertSame($encryptedStale1, $timeoutStore->get($cacheKey));
    }

    public function test_cache_put_returning_false_reports_zero_cached_seconds(): void
    {
        Event::fake([MoncashAccessTokenIssued::class]);

        $failingPutStore = new class extends \Illuminate\Cache\ArrayStore {
            public function put($key, $value, $seconds): bool
            {
                return false;
            }
        };

        $failingPutFactory = new class($failingPutStore) implements \Illuminate\Contracts\Cache\Factory {
            public function __construct(private readonly \Illuminate\Cache\ArrayStore $store) {}
            public function store($name = null): \Illuminate\Contracts\Cache\Repository
            {
                return new \Illuminate\Cache\Repository($this->store);
            }
        };

        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'tok-no-store', 'expires_in' => 59], 200),
        ]);

        $auth = new \LouCov\LaravelMonCashApi\Authentication(
            $this->app->make(\LouCov\LaravelMonCashApi\Support\Config::class),
            $this->app->make(\Illuminate\Http\Client\Factory::class),
            $failingPutFactory,
            $this->app->make(\Illuminate\Contracts\Events\Dispatcher::class),
        );

        self::assertSame('tok-no-store', $auth->getAccessToken());
        Event::assertDispatched(
            MoncashAccessTokenIssued::class,
            fn (MoncashAccessTokenIssued $e): bool => $e->expiresIn === 59 && $e->cachedForSeconds === 0,
        );
    }

    public function test_sensitive_token_parameters_are_annotated(): void
    {
        $writeMethod = new \ReflectionMethod(\LouCov\LaravelMonCashApi\Authentication::class, 'writeCachedToken');
        $writeTokenParam = $writeMethod->getParameters()[2];
        self::assertNotEmpty($writeTokenParam->getAttributes(\SensitiveParameter::class));

        $refreshMethod = new \ReflectionMethod(\LouCov\LaravelMonCashApi\Authentication::class, 'refreshAccessTokenIfMatches');
        self::assertNotEmpty($refreshMethod->getParameters()[0]->getAttributes(\SensitiveParameter::class));
    }

    public function test_transfer_replays_once_on_401_with_same_reference_and_preserves_reference_when_omitted_by_gateway(): void
    {
        $oauthCalls = 0;
        $seenReferences = [];

        Http::fake([
            '*/Api/oauth/token' => function () use (&$oauthCalls) {
                $oauthCalls++;

                return Http::response(['access_token' => "tok-{$oauthCalls}", 'expires_in' => 59], 200);
            },
            '*/Api/v1/Transfert' => function (Request $request) use (&$seenReferences) {
                $seenReferences[] = $request->data()['reference'] ?? null;

                if (count($seenReferences) === 1) {
                    return Http::response(['error' => 'invalid_token'], 401);
                }

                // Official Digicel Transfert response omits `reference` and formats receiver locally:
                return Http::response([
                    'path' => '/Api/v1/Transfert',
                    'transfer' => [
                        'transaction_id' => 'TR-401-OK',
                        'amount'         => 500.0,
                        'receiver'       => '37000000',
                        'message'        => 'successful',
                        'desc'           => 'Payout',
                    ],
                    'status' => 200,
                ], 200);
            },
        ]);

        $transfer = MoncashApi::transfer(500, '+509-3700-0000', 'Payout');

        self::assertTrue($transfer->isSuccessful());
        self::assertSame(2, $oauthCalls);
        self::assertCount(2, $seenReferences);
        self::assertSame($seenReferences[0], $seenReferences[1]);
        self::assertSame($seenReferences[0], $transfer->reference());
    }

    public function test_transfer_connection_exception_exposes_auto_generated_reference_and_is_not_retryable(): void
    {
        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 59], 200),
            '*/Api/v1/Transfert' => fn () => throw new ConnectionException('cURL error 28: Operation timed out with Authorization: Bearer secret.jwt.val'),
        ]);

        try {
            MoncashApi::transfer(500, '50937000000', 'Payout');
            self::fail('Expected MoncashConnectionException.');
        } catch (MoncashConnectionException $e) {
            self::assertFalse($e->isRetryable());
            self::assertNotNull($e->transferReference());
            self::assertSame(32, strlen((string) $e->transferReference()));
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('secret.jwt.val', $e->getMessage());
        }
    }

    public function test_token_issued_event_is_dispatched_even_when_token_cache_is_disabled(): void
    {
        Event::fake([MoncashAccessTokenIssued::class]);
        config()->set('moncash.token_cache.enabled', false);

        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'uncached-tok', 'expires_in' => 59], 200),
            '*/Api/v1/RetrieveOrderPayment' => Http::response([
                'payment' => [
                    'reference'      => 'ORD-NOCACHE',
                    'transaction_id' => 'TX-NOCACHE',
                    'cost'           => 1000,
                    'message'        => 'successful',
                ],
            ], 200),
        ]);

        MoncashApi::paymentDetailsByOrderId('ORD-NOCACHE');

        Event::assertDispatched(
            MoncashAccessTokenIssued::class,
            fn (MoncashAccessTokenIssued $e): bool => $e->expiresIn === 59 && $e->cachedForSeconds === 0,
        );
    }

    public function test_prefunded_read_endpoints_use_documented_paths_and_validate_responses(): void
    {
        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 59], 200),
            '*/Api/v1/PrefundedTransactionStatus' => Http::response(['transStatus' => 'successful'], 200),
            '*/Api/v1/PrefundedBalance' => Http::response(['balance' => ['balance' => 1200.5, 'message' => 'successful']], 200),
            '*/Api/v1/CustomerStatus' => Http::response(['customerStatus' => ['type' => 'fullykyc', 'status' => ['registered', 'active']]], 200),
            '*/Api/v1/Transfert' => Http::response([], 500),
        ]);

        self::assertTrue(MoncashApi::transferStatus('REF-42')->isSuccessful());
        self::assertSame(1200.5, MoncashApi::prefundedBalance()->amount());
        $customer = MoncashApi::customerStatus('50937000000');
        self::assertTrue($customer->isRegistered());
        self::assertTrue($customer->isActive());
        self::assertTrue($customer->isFullyVerified());

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/PrefundedTransactionStatus'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/PrefundedBalance') && $request->method() === 'GET');
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/CustomerStatus'));
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/Transfert'));
    }

    public function test_prefunded_get_refreshes_on_401_and_emits_failed_event_for_invalid_payload(): void
    {
        Event::fake([MoncashRequestFailed::class, MoncashRequestSucceeded::class]);
        $oauthCalls = 0;
        Http::fake([
            '*/Api/oauth/token' => function () use (&$oauthCalls) {
                $oauthCalls++;

                return Http::response(['access_token' => 'get-token-' . $oauthCalls, 'expires_in' => 59], 200);
            },
            '*/Api/v1/PrefundedBalance' => Http::sequence()
                ->push(['error' => 'invalid_token'], 401)
                ->push(['balance' => ['balance' => 123.5, 'message' => 'successful']], 200)
                ->push(['balance' => []], 200),
        ]);

        self::assertSame(123.5, MoncashApi::prefundedBalance()->amount());
        self::assertSame(2, $oauthCalls);

        try {
            MoncashApi::prefundedBalance();
            self::fail('Expected malformed GET response to throw.');
        } catch (MoncashRequestException $e) {
            self::assertSame(200, $e->statusCode());
        }

        Event::assertDispatched(MoncashRequestFailed::class, fn (MoncashRequestFailed $e): bool => $e->endpoint === 'prefunded_balance' && $e->status === 200);
        Event::assertDispatched(MoncashRequestSucceeded::class, fn (MoncashRequestSucceeded $e): bool => $e->endpoint === 'prefunded_balance' && $e->status === 200);
    }

    public function test_transfer_rejects_malformed_returned_receiver_and_balance_rejects_infinite_numeric_strings(): void
    {
        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'tok', 'expires_in' => 59], 200),
            '*/Api/v1/Transfert' => Http::sequence()
                ->push([
                    'transfer' => [
                        'transaction_id' => 'TR-VALID-PLUS',
                        'amount'         => 500,
                        'receiver'       => '+50937000000',
                        'reference'      => 'REF-PLUS',
                        'message'        => 'successful',
                    ],
                ], 200)
                ->push([
                    'transfer' => [
                        'transaction_id' => 'TR-BAD-PHONE',
                        'amount'         => 500,
                        'receiver'       => 'invalid-50937000000',
                        'reference'      => 'REF-BAD',
                        'message'        => 'successful',
                    ],
                ], 200),
            '*/Api/v1/PrefundedBalance' => Http::response([
                'balance' => ['balance' => '1e999', 'message' => 'successful'],
            ], 200),
            '*/Api/v1/CustomerStatus' => Http::response([
                'customerStatus' => ['type' => 'fullykc', 'status' => ['registered', 'active']],
            ], 200),
        ]);

        $ok = MoncashApi::transfer(500, '50937000000', 'Payout', 'REF-PLUS');
        self::assertSame('TR-VALID-PLUS', $ok->transactionId());

        try {
            MoncashApi::transfer(500, '50937000000', 'Payout', 'REF-BAD');
            self::fail('Expected malformed returned receiver to be rejected.');
        } catch (MoncashRequestException $e) {
            self::assertFalse($e->isRetryable());
            self::assertSame('REF-BAD', $e->transferReference());
        }

        try {
            MoncashApi::prefundedBalance();
            self::fail('Expected non-finite balance string `1e999` to be rejected.');
        } catch (MoncashRequestException $e) {
            self::assertSame(200, $e->statusCode());
        }

        self::assertTrue(MoncashApi::customerStatus('50937000000')->isFullyVerified());
    }

    public function test_exception_stack_traces_hide_response_objects_and_tokens_when_ignore_args_is_disabled(): void
    {
        $previousIgnoreArgs = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        /** @var \ArrayObject<int, MoncashRequestFailed> $capturedEvents */
        $capturedEvents = new \ArrayObject();
        Event::listen(MoncashRequestFailed::class, static function (MoncashRequestFailed $event) use ($capturedEvents): void {
            $capturedEvents->append($event);
        });

        Http::fake([
            '*/Api/oauth/token' => Http::response(['access_token' => 'trace-secret-bearer-xyz', 'expires_in' => 59], 200),
            '*/Api/v1/CreatePayment' => Http::sequence()
                ->push(['error_description' => 'upstream failure', 'access_token' => 'raw-500-secret'], 500)
                ->push(['payment_token' => ['token' => 'unredacted-payment-token-secret']], 202),
        ]);

        $extractPackageFrames = static fn (MoncashRequestException $exception): array => array_values(array_filter(
            $exception->getTrace(),
            static fn (array $frame): bool => str_starts_with((string) ($frame['class'] ?? ''), 'LouCov\\LaravelMonCashApi\\'),
        ));

        try {
            foreach (['ORD-TRACE-500', 'ORD-TRACE-202'] as $orderId) {
                $capturedEvents->exchangeArray([]);

                try {
                    MoncashApi::payment(500, $orderId);
                    self::fail("Expected MoncashRequestException for `$orderId`.");
                } catch (MoncashRequestException $e) {
                    $traceString = $e->getTraceAsString();
                    self::assertStringContainsString('SensitiveParameterValue', $traceString);
                    self::assertStringNotContainsString('trace-secret-bearer-xyz', $traceString);
                    self::assertStringNotContainsString('raw-500-secret', $traceString);
                    self::assertStringNotContainsString('unredacted-payment-token-secret', $traceString);

                    $packageTraceDump = print_r($extractPackageFrames($e), true);
                    self::assertStringContainsString('SensitiveParameterValue', $packageTraceDump);
                    self::assertStringNotContainsString('trace-secret-bearer-xyz', $packageTraceDump);
                    self::assertStringNotContainsString('raw-500-secret', $packageTraceDump);
                    self::assertStringNotContainsString('unredacted-payment-token-secret', $packageTraceDump);

                    $dispatched = $capturedEvents[0] ?? null;
                    self::assertInstanceOf(MoncashRequestFailed::class, $dispatched);
                    $eventPackageDump = print_r($extractPackageFrames($dispatched->exception), true);
                    self::assertStringNotContainsString('trace-secret-bearer-xyz', $eventPackageDump);
                    self::assertStringNotContainsString('raw-500-secret', $eventPackageDump);
                    self::assertStringNotContainsString('unredacted-payment-token-secret', $eventPackageDump);
                }
            }
        } finally {
            if ($previousIgnoreArgs !== false) {
                ini_set('zend.exception_ignore_args', (string) $previousIgnoreArgs);
            }
        }
    }

    public function test_transaction_validation_oauth_401_503_retryability_and_customer_status_strictness(): void
    {
        $oauthCalls = 0;
        Http::fake([
            '*/Api/oauth/token' => function () use (&$oauthCalls) {
                $oauthCalls++;

                // Calls 2..4 cover the initial refresh attempt + 2 automatic OAuth HTTP retries.
                if ($oauthCalls >= 2 && $oauthCalls <= 4) {
                    return Http::response('OAuth Service Unavailable', 503);
                }

                if ($oauthCalls === 5) {
                    return Http::response(['unexpected_raw' => 'opaque-oauth-body-fragment'], 200);
                }

                return Http::response(['access_token' => 'tok-' . $oauthCalls, 'expires_in' => 59], 200);
            },
            '*/Api/v1/Transfert' => Http::response(['error' => 'invalid_token'], 401),
            '*/Api/v1/RetrieveOrderPayment' => Http::sequence()
                ->push(['payment' => ['reference' => 'ORD-ONLY-REF']], 200)
                ->push(['payment' => ['reference' => 'ORD-INCOMPLETE-OK', 'message' => 'successful']], 200)
                ->push(['payment' => ['reference' => 'ORD-FAILED', 'message' => 'failed']], 200),
            '*/Api/v1/CustomerStatus' => Http::sequence()
                ->push(['customerStatus' => ['type' => ['bad'], 'status' => ['registered']]], 200)
                ->push(['customerStatus' => ['type' => 'fullykc', 'status' => ['registered', 123]]], 200),
            '*/Api/v1/CreatePayment' => Http::response([
                'payment_token' => [
                    'token'   => '  padded-gateway-token  ',
                    'created' => '2026-12-29 12:00:00:000',
                    'expired' => '2026-12-29 12:10:00:000',
                ],
            ], 202),
        ]);

        // 1) Transfer receives 401, then OAuth refresh fails with 503: must stay non-retryable and keep transferReference.
        try {
            MoncashApi::transfer(500, '50937000000', 'Payout', 'REF-401-503');
            self::fail('Expected AuthenticationException during 401 refresh.');
        } catch (AuthenticationException $e) {
            self::assertSame(503, $e->statusCode());
            self::assertFalse($e->isRetryable());
            self::assertSame('REF-401-503', $e->transferReference());
        }

        // 2) Next call triggers OAuth call #3 (HTTP 200 without access_token): raw OAuth body is never retained.
        config()->set('moncash.token_cache.enabled', false);
        try {
            MoncashApi::prefundedBalance();
            self::fail('Expected AuthenticationException when access_token is missing.');
        } catch (AuthenticationException $e) {
            self::assertStringNotContainsString('opaque-oauth-body-fragment', json_encode($e->context(), JSON_THROW_ON_ERROR));
        }

        // 3) RetrieveOrderPayment rejects reference-only and incomplete "successful" payloads, but accepts failed status.
        foreach (['ORD-ONLY-REF', 'ORD-INCOMPLETE-OK'] as $orderId) {
            try {
                MoncashApi::paymentDetailsByOrderId($orderId);
                self::fail("Expected incomplete payment payload for `$orderId` to be rejected.");
            } catch (MoncashRequestException $e) {
                self::assertSame(200, $e->statusCode());
            }
        }

        $failedTx = MoncashApi::paymentDetailsByOrderId('ORD-FAILED');
        self::assertFalse($failedTx->isSuccessful());
        self::assertSame('failed', $failedTx->message());

        // 4) CustomerStatus rejects non-string type or status entries.
        for ($i = 0; $i < 2; $i++) {
            try {
                MoncashApi::customerStatus('50937000000');
                self::fail('Expected malformed customerStatus entry to be rejected.');
            } catch (MoncashRequestException $e) {
                self::assertSame(200, $e->statusCode());
            }
        }

        // 5) PaymentService keeps DTO token and redirect URL token identical.
        $createdPayment = MoncashApi::payment(1000, 'ORD-TOKEN-SYNC');
        self::assertSame('padded-gateway-token', $createdPayment->token());
        self::assertStringEndsWith('?token=padded-gateway-token', $createdPayment->redirectUrl);
    }

    public function test_oauth_token_is_encrypted_in_cache_and_native_laravel_cache_events_and_associative_customer_status_is_rejected(): void
    {
        /** @var \ArrayObject<int, mixed> $observedValues */
        $observedValues = new \ArrayObject();

        Event::listen(
            [
                \Illuminate\Cache\Events\WritingKey::class,
                \Illuminate\Cache\Events\KeyWritten::class,
                \Illuminate\Cache\Events\CacheHit::class,
            ],
            static function (object $event) use ($observedValues): void {
                if (property_exists($event, 'value')) {
                    $observedValues->append($event->value);
                }
            },
        );

        Http::fake([
            '*/Api/oauth/token' => Http::sequence()
                ->push(['access_token' => 'plaintext-oauth-bearer-secret-999', 'expires_in' => 59], 200)
                ->push(['access_token' => 'reissued-after-tamper-888', 'expires_in' => 59], 200),
            '*/Api/v1/CustomerStatus' => Http::response([
                'customerStatus' => [
                    'type'   => 'fullykc',
                    'status' => ['first' => 'registered'],
                ],
            ], 200),
        ]);

        $auth = $this->app->make(\LouCov\LaravelMonCashApi\Authentication::class);
        $config = $this->app->make(\LouCov\LaravelMonCashApi\Support\Config::class);
        $store = $this->app->make('cache')->store();
        $cacheKey = $config->tokenCacheKey();

        // 1st call writes to cache; 2nd call hits cache.
        self::assertSame('plaintext-oauth-bearer-secret-999', $auth->getAccessToken());
        self::assertSame('plaintext-oauth-bearer-secret-999', $auth->getAccessToken());

        $rawCached = $store->get($cacheKey);
        self::assertIsString($rawCached);
        self::assertStringStartsWith('mc1:', $rawCached);
        self::assertStringNotContainsString('plaintext-oauth-bearer-secret-999', $rawCached);

        self::assertNotEmpty($observedValues->getArrayCopy());
        foreach ($observedValues as $eventValue) {
            self::assertIsString($eventValue);
            self::assertStringStartsWith('mc1:', $eventValue);
            self::assertStringNotContainsString('plaintext-oauth-bearer-secret-999', $eventValue);
        }

        // Tampered or unencrypted cache entries must be treated as a cache miss.
        $store->put($cacheKey, 'plaintext-injected-token', 49);
        self::assertSame('reissued-after-tamper-888', $auth->getAccessToken());

        // Associative JSON object for `customerStatus.status` must be rejected by `array_is_list()`.
        try {
            MoncashApi::customerStatus('50937000000');
            self::fail('Expected associative customerStatus.status object to be rejected.');
        } catch (MoncashRequestException $e) {
            self::assertSame(200, $e->statusCode());
        }

        // Invalid `paths.redirect` or `gateway_timezone` updated at runtime on already-resolved
        // singletons must fail immediately before opening a payment session.
        config()->set('moncash.paths.redirect', '/Payment/Redirect');

        try {
            MoncashApi::payment(500, 'ORD-BAD-REDIRECT');
            self::fail('Expected invalid redirect path to fail before CreatePayment.');
        } catch (MoncashException) {
            Http::assertNotSent(static fn (Request $r): bool => str_ends_with($r->url(), '/v1/CreatePayment'));
        }

        config()->set('moncash.paths.redirect', '/Payment/Redirect?token=');
        config()->set('moncash.gateway_timezone', 'Invalid/Zone');

        try {
            MoncashApi::payment(500, 'ORD-BAD-TIMEZONE');
            self::fail('Expected invalid gateway_timezone to fail before CreatePayment.');
        } catch (MoncashException) {
            Http::assertNotSent(static fn (Request $r): bool => str_ends_with($r->url(), '/v1/CreatePayment'));
        }
    }
}
