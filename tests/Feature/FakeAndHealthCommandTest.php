<?php

namespace LouCov\LaravelMonCashApi\Tests\Feature;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LouCov\LaravelMonCashApi\ComposerScripts;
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

        $fake->fakeTransactionById('TX-ALIAS', MoncashFake::transactionResponse('ORD-ALIAS', 1500, 'TX-ALIAS'));
        self::assertTrue($fake->paymentDetailsByTransationId('TX-ALIAS')->matches('ORD-ALIAS', 1500, 'TX-ALIAS'));

        $transfer = $gateway->transfer(500, '50937112233', 'Test', 'REF-FAKE-1');
        self::assertSame(500, $transfer->amount());
        self::assertSame('REF-FAKE-1', $transfer->reference());
        self::assertTrue($transfer->isSuccessful());

        $fake->fakeTransferStatus('REF-FAKE-1', new \LouCov\LaravelMonCashApi\Responses\TransferStatusResponse('successful', []));
        self::assertTrue($gateway->transferStatus('REF-FAKE-1')->isSuccessful());

        $fake->assertPaymentCreatedFor(3000, 'ORD-77');
        $fake->assertPaymentCount(1);
        $fake->assertOrderLookedUp('ORD-77');
        $fake->assertTransferSent(fn (int $amount, string $receiver, string $desc, string $reference): bool => $amount === 500 && $receiver === '50937112233' && $reference === 'REF-FAKE-1');

        try {
            MoncashApi::payment(150.99, 'ORD-DEC');
            self::fail('Expected InvalidArgumentException on fake payment with decimals.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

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
        $sharedDir = $tmpDir . '/shared';
        $releaseDir = $tmpDir . '/release';
        mkdir($sharedDir, 0700, true);
        mkdir($releaseDir, 0700, true);

        try {
            file_put_contents($sharedDir . '/.env', "APP_NAME=Demo\n");
            symlink($sharedDir . '/.env', $releaseDir . '/.env');

            $sync = new EnvFileSynchronizer($releaseDir);
            $added = $sync->sync();

            self::assertTrue(is_link($releaseDir . '/.env'), 'Expected .env symlink to be preserved.');
            self::assertArrayHasKey('.env', $added);
            self::assertContains('MONCASH_SANDBOX', $added['.env']);
            self::assertStringContainsString('MONCASH_SANDBOX=true', (string) file_get_contents($sharedDir . '/.env'));

            // Simulate user adding optional package variables manually.
            file_put_contents(
                $sharedDir . '/.env',
                file_get_contents($sharedDir . '/.env') . "MONCASH_CACHE_STORE=redis\nMONCASH_FORBID_SANDBOX_IN_PRODUCTION=true\n",
            );

            $removed = $sync->unsync();
            self::assertTrue(is_link($releaseDir . '/.env'), 'Expected .env symlink to remain a symlink after unsync.');
            self::assertContains('MONCASH_CACHE_STORE', $removed['.env']);
            self::assertContains('MONCASH_FORBID_SANDBOX_IN_PRODUCTION', $removed['.env']);
            self::assertSame("APP_NAME=Demo\n", file_get_contents($sharedDir . '/.env'));
        } finally {
            @unlink($releaseDir . '/.env');
            @unlink($sharedDir . '/.env');
            @rmdir($releaseDir);
            @rmdir($sharedDir);
            @rmdir($tmpDir);
        }
    }

    public function test_env_synchronizer_respects_export_syntax_and_readonly_files(): void
    {
        $tmpDir = sys_get_temp_dir() . '/moncash-export-ro-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);

        try {
            // 1) `export MONCASH_SANDBOX=false` must be recognized so sandbox=true is NEVER appended.
            file_put_contents($tmpDir . '/.env', "APP_ENV=production\nexport MONCASH_SANDBOX=false\n");
            $sync = new EnvFileSynchronizer($tmpDir);
            $added = $sync->sync();

            self::assertNotContains('MONCASH_SANDBOX', $added['.env'] ?? []);
            $after = (string) file_get_contents($tmpDir . '/.env');
            self::assertSame(1, substr_count($after, 'MONCASH_SANDBOX'));
            self::assertStringContainsString('export MONCASH_SANDBOX=false', $after);

            // 2) Read-only `.env` inside a writable directory must be left untouched.
            $roDir = $tmpDir . '/ro';
            mkdir($roDir, 0700, true);
            $roEnv = $roDir . '/.env';
            file_put_contents($roEnv, "APP_NAME=Locked\n");
            chmod($roEnv, 0444);

            $roSync = new EnvFileSynchronizer($roDir);
            self::assertSame([], $roSync->sync());
            self::assertSame("APP_NAME=Locked\n", file_get_contents($roEnv));

            chmod($roEnv, 0644);
            @unlink($roEnv);
            @rmdir($roDir);
        } finally {
            @unlink($tmpDir . '/.env');
            @rmdir($tmpDir);
        }
    }

    public function test_pre_package_uninstall_hook_preserves_config_and_env_and_removes_only_hook(): void
    {
        $tmpDir = sys_get_temp_dir() . '/moncash-uninstall-' . bin2hex(random_bytes(6));
        mkdir($tmpDir . '/config', 0700, true);
        mkdir($tmpDir . '/vendor', 0700, true);

        $configContent = "<?php return ['sandbox' => false];\n";
        $envContent = "APP_NAME=Prod\nMONCASH_SANDBOX=false\nMONCASH_CLIENT_ID=keep-me\n";

        file_put_contents($tmpDir . '/config/moncash.php', $configContent);
        file_put_contents($tmpDir . '/.env', $envContent);
        file_put_contents($tmpDir . '/composer.json', json_encode([
            'scripts' => [
                'pre-package-uninstall' => [
                    'Illuminate\\Foundation\\ComposerScripts::prePackageUninstall',
                    'LouCov\\LaravelMonCashApi\\ComposerScripts::prePackageUninstall',
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $event = new class($tmpDir . '/vendor') {
            public function __construct(private readonly string $vendorDir)
            {
            }

            public function getOperation(): object
            {
                return new class {
                    public function getPackage(): object
                    {
                        return new class {
                            public function getName(): string
                            {
                                return 'loucov/laravel-moncash-api';
                            }
                        };
                    }
                };
            }

            public function getComposer(): object
            {
                $vendorDir = $this->vendorDir;

                return new class($vendorDir) {
                    public function __construct(private readonly string $vendorDir)
                    {
                    }

                    public function getConfig(): object
                    {
                        $vendorDir = $this->vendorDir;

                        return new class($vendorDir) {
                            public function __construct(private readonly string $vendorDir)
                            {
                            }

                            public function get(string $key): ?string
                            {
                                return $key === 'vendor-dir' ? $this->vendorDir : null;
                            }
                        };
                    }
                };
            }
        };

        try {
            ComposerScripts::prePackageUninstall($event);

            self::assertSame($configContent, file_get_contents($tmpDir . '/config/moncash.php'));
            self::assertSame($envContent, file_get_contents($tmpDir . '/.env'));

            $composer = json_decode((string) file_get_contents($tmpDir . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(
                ['Illuminate\\Foundation\\ComposerScripts::prePackageUninstall'],
                $composer['scripts']['pre-package-uninstall'],
            );
        } finally {
            @unlink($tmpDir . '/config/moncash.php');
            @rmdir($tmpDir . '/config');
            @rmdir($tmpDir . '/vendor');
            @unlink($tmpDir . '/.env');
            @unlink($tmpDir . '/composer.json');
            @rmdir($tmpDir);
        }
    }
}
