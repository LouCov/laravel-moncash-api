<?php

namespace LouCov\LaravelMonCashApi\Tests\Feature;

use Illuminate\Support\Facades\Http;
use LouCov\LaravelMonCashApi\Contracts\MoncashGateway;
use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Facades\MoncashApi;
use LouCov\LaravelMonCashApi\Support\EnvFileSynchronizer;
use LouCov\LaravelMonCashApi\Testing\MoncashFake;
use LouCov\LaravelMonCashApi\Tests\TestCase;

final class FakeAndHealthCommandTest extends TestCase
{
    public function test_moncash_fake_replaces_both_facade_and_injected_contract(): void
    {
        $fake = MoncashApi::fake();
        $fake->fakeTransactionByOrderId('ORD-77', MoncashFake::transactionResponse('ORD-77', 3000, 'TX-77'));

        $fake->assertNothingSent();

        // Used through the Facade:
        $payment = MoncashApi::payment(3000, 'ORD-77');
        self::assertFalse($payment->paymentToken->isExpired(30));

        // Used through dependency injection of the MoncashGateway contract:
        $gateway = $this->app->make(MoncashGateway::class);
        $tx = $gateway->paymentDetailsByOrderId('ORD-77');
        self::assertTrue($tx->matches('ORD-77', 3000, 'TX-77'));

        $transfer = $gateway->transfer(500, '50937112233', 'Test');
        self::assertSame(500, $transfer->amount());

        $fake->assertPaymentCreatedFor(3000, 'ORD-77');
        $fake->assertPaymentCount(1);
        $fake->assertOrderLookedUp('ORD-77');
        $fake->assertTransferSent(fn (int $amount, string $receiver): bool => $amount === 500 && $receiver === '50937112233');

        // Default lookup behaviour for unstubbed orders is 404 Not Found:
        try {
            $gateway->paymentDetailsByOrderId('ORD-UNKNOWN');
            self::fail('Expected 404 exception.');
        } catch (MoncashRequestException $e) {
            self::assertTrue($e->isNotFound());
        }
    }

    public function test_health_command_reports_ok_and_outage_states(): void
    {
        Http::fake([
            '*/Api/oauth/token' => Http::sequence()
                ->push(['access_token' => 'healthy-token', 'expires_in' => 59], 200)
                ->push('<html><body>500 Server Error</body></html>', 500, ['Content-Type' => 'text/html'])
                ->push(['error' => 'invalid_client'], 401),
        ]);

        config()->set('moncash.http.retries', 0);

        $this->artisan('moncash:health')
            ->expectsOutputToContain('MonCash OAuth access token obtained successfully.')
            ->assertSuccessful();

        // Outage (HTTP 500 HTML) -> retryable = true, excerpt captured:
        \Illuminate\Support\Facades\Artisan::call('moncash:health', ['--json' => true]);
        $outage = json_decode(\Illuminate\Support\Facades\Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        self::assertFalse($outage['ok']);
        self::assertSame(500, $outage['http_status']);
        self::assertTrue($outage['retryable']);
        self::assertSame('500 Server Error', $outage['context']['body_excerpt'] ?? null);

        // Bad credentials (HTTP 401) -> retryable = false:
        \Illuminate\Support\Facades\Artisan::call('moncash:health', ['--json' => true]);
        $unauth = json_decode(\Illuminate\Support\Facades\Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        self::assertFalse($unauth['ok']);
        self::assertSame(401, $unauth['http_status']);
        self::assertFalse($unauth['retryable']);
    }

    public function test_env_synchronizer_cleans_up_both_default_and_optional_variables(): void
    {
        $tmpDir = sys_get_temp_dir() . '/moncash-sync-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);

        try {
            file_put_contents($tmpDir . '/.env', "APP_NAME=Demo\n");

            $sync = new EnvFileSynchronizer($tmpDir);
            $added = $sync->sync();

            self::assertArrayHasKey('.env', $added);
            self::assertContains('MONCASH_SANDBOX', $added['.env']);

            // Simulate user adding optional package variables manually.
            file_put_contents(
                $tmpDir . '/.env',
                file_get_contents($tmpDir . '/.env') . "MONCASH_CACHE_STORE=redis\nMONCASH_FORBID_SANDBOX_IN_PRODUCTION=true\n",
            );

            $removed = $sync->unsync();
            self::assertContains('MONCASH_CACHE_STORE', $removed['.env']);
            self::assertContains('MONCASH_FORBID_SANDBOX_IN_PRODUCTION', $removed['.env']);
            self::assertSame("APP_NAME=Demo\n", file_get_contents($tmpDir . '/.env'));
        } finally {
            @unlink($tmpDir . '/.env');
            @rmdir($tmpDir);
        }
    }
}
