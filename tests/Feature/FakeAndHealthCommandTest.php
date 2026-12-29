<?php

namespace LouCov\LaravelMonCashApi\Tests\Feature;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LouCov\LaravelMonCashApi\ComposerScripts;
use LouCov\LaravelMonCashApi\Contracts\MoncashGateway;
use LouCov\LaravelMonCashApi\Exceptions\MoncashRequestException;
use LouCov\LaravelMonCashApi\Facades\MoncashApi;
use LouCov\LaravelMonCashApi\Responses\TransferStatusResponse;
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
        // Intentionally exercise the deprecated back-compat alias without triggering IDE deprecation warnings.
        $deprecatedAlias = 'paymentDetailsByTransationId';
        self::assertTrue($fake->{$deprecatedAlias}('TX-ALIAS')->matches('ORD-ALIAS', 1500, 'TX-ALIAS'));

        $transfer = $gateway->transfer(500, '50937112233', 'Test', 'REF-FAKE-1');
        self::assertSame(500, $transfer->amount());
        self::assertSame('REF-FAKE-1', $transfer->reference());
        self::assertTrue($transfer->isSuccessful());

        $fake->fakeTransferStatus('REF-FAKE-1', new TransferStatusResponse('successful', []));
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

    public function test_fake_records_prefunded_lookups_and_resolves_closures(): void
    {
        $fake = MoncashApi::fake();
        $fake->fakeTransferStatus('REF-1', fn (string $ref) => new TransferStatusResponse('successful', ['reference' => $ref]));
        $fake->fakeTransferStatus('REF-FACTORY', MoncashFake::transferStatusResponse());
        $fake->fakeBalance(MoncashFake::prefundedBalanceResponse(501.5));
        $fake->fakeCustomerStatus('50937000000', MoncashFake::customerStatusResponse());

        self::assertSame('REF-1', MoncashApi::transferStatus('REF-1')->raw['reference']);
        self::assertTrue(MoncashApi::transferStatus('REF-FACTORY')->isSuccessful());
        self::assertSame(501.5, MoncashApi::prefundedBalance()->amount());

        // Stubbed as `50937000000`, queried with local 8-digit and formatted E.164 variants:
        $customerLocal = MoncashApi::customerStatus('37000000');
        self::assertTrue($customerLocal->isRegistered());
        self::assertTrue($customerLocal->isActive());
        self::assertTrue($customerLocal->isFullyVerified());
        self::assertTrue(MoncashApi::customerStatus('+509 3700-0000')->isFullyVerified());

        $fake->assertTransferStatusChecked('REF-1');
        $fake->assertTransferStatusChecked('REF-FACTORY');
        $fake->assertPrefundedBalanceChecked();
        $fake->assertCustomerStatusChecked('50937000000');
        $fake->assertCustomerStatusChecked('37000000');
        $fake->assertCustomerStatusChecked('+509-3700-0000');
        self::assertCount(5, $fake->recorded());
    }

    public function test_fake_records_failed_calls_and_validates_references_like_the_gateway(): void
    {
        $fake = MoncashApi::fake();
        foreach ([' REF-1', str_repeat('R', 65)] as $invalid) {
            try {
                MoncashApi::transferStatus($invalid);
                self::fail('Expected an invalid transfer reference.');
            } catch (InvalidArgumentException) {
                $fake->assertNothingSent();
            }
        }

        $fake->fakeTransferStatus('REF-1', new MoncashRequestException('forbidden', 403));
        $fake->fakeBalance(new MoncashRequestException('outage', 503));
        $fake->fakeCustomerStatus('50937000000', fn () => new MoncashRequestException('invalid account', 400));
        foreach ([
            [fn () => MoncashApi::transferStatus('MISSING'), 404],
            [fn () => MoncashApi::transferStatus('REF-1'), 403],
            [fn () => MoncashApi::prefundedBalance(), 503],
            [fn () => MoncashApi::customerStatus('50937000000'), 400],
        ] as [$call, $status]) {
            try {
                $call();
                self::fail('Expected the fake to throw.');
            } catch (MoncashRequestException $e) {
                self::assertSame($status, $e->statusCode());
            }
        }
        self::assertCount(4, $fake->recorded());
        $fake->assertTransferStatusChecked('MISSING');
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

        // Misconfigured gateway_timezone -> fails before hitting OAuth:
        config()->set('moncash.gateway_timezone', 'Invalid/Timezone');
        \Illuminate\Support\Facades\Artisan::call('moncash:health', ['--json' => true]);
        $badTz = json_decode(\Illuminate\Support\Facades\Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        self::assertFalse($badTz['ok']);
        self::assertFalse($badTz['retryable']);
        self::assertStringContainsString('gateway_timezone', (string) $badTz['error']);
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

            // 3) Multiline quoted MonCash values must be removed completely on unsync
            // without corrupting the file or stripping inner lines of unrelated variables.
            $multiDir = $tmpDir . '/multi';
            mkdir($multiDir, 0700, true);
            $multiEnv = $multiDir . '/.env';
            file_put_contents(
                $multiEnv,
                "APP_NAME=Demo\n"
                . "MONCASH_SECRET_KEY=\"first-secret-line\nsecond-secret-line\nthird-secret-line\"\n"
                . "APP_NOTES=\"keep-first\nMONCASH_SANDBOX=true\nkeep-last\"\n"
                . "MONCASH_CLIENT_ID='single-line-1\nsingle-line-2'\n"
                . "DB_CONNECTION=sqlite\n",
            );

            $multiSync = new EnvFileSynchronizer($multiDir);
            $removed = $multiSync->unsync();

            self::assertContains('MONCASH_SECRET_KEY', $removed['.env'] ?? []);
            self::assertContains('MONCASH_CLIENT_ID', $removed['.env'] ?? []);

            $parsed = \Dotenv\Dotenv::createImmutable($multiDir)->load();
            self::assertSame('Demo', $parsed['APP_NAME'] ?? null);
            self::assertSame("keep-first\nMONCASH_SANDBOX=true\nkeep-last", $parsed['APP_NOTES'] ?? null);
            self::assertSame('sqlite', $parsed['DB_CONNECTION'] ?? null);
            self::assertArrayNotHasKey('MONCASH_SECRET_KEY', $parsed);
            self::assertArrayNotHasKey('MONCASH_CLIENT_ID', $parsed);

            @unlink($multiEnv);
            @rmdir($multiDir);

            // 4) Quoted key names, backticks in unquoted values, and unterminated multiline strings.
            $edgeDir = $tmpDir . '/edge';
            mkdir($edgeDir, 0700, true);
            $edgeEnv = $edgeDir . '/.env';
            file_put_contents(
                $edgeEnv,
                "\"MONCASH_SANDBOX\"=false\n"
                . "'MONCASH_CLIENT_ID'=quoted-id\n"
                . "MONCASH_SECRET_KEY=`tick-without-closing\n"
                . "APP_KEEP=preserved\n",
            );

            $edgeSync = new EnvFileSynchronizer($edgeDir);
            $edgeAdded = $edgeSync->sync();
            self::assertNotContains('MONCASH_SANDBOX', $edgeAdded['.env'] ?? []);
            self::assertNotContains('MONCASH_CLIENT_ID', $edgeAdded['.env'] ?? []);
            self::assertNotContains('MONCASH_SECRET_KEY', $edgeAdded['.env'] ?? []);

            $edgeRemoved = $edgeSync->unsync();
            self::assertContains('MONCASH_SANDBOX', $edgeRemoved['.env'] ?? []);
            self::assertContains('MONCASH_CLIENT_ID', $edgeRemoved['.env'] ?? []);
            self::assertContains('MONCASH_SECRET_KEY', $edgeRemoved['.env'] ?? []);
            self::assertSame("APP_KEEP=preserved\n", file_get_contents($edgeEnv));

            // Unterminated multiline double-quoted value must abort both sync() and unsync() untouched.
            $brokenContent = "APP_BROKEN=\"unclosed\nMONCASH_SANDBOX=true\n";
            file_put_contents($edgeEnv, $brokenContent);

            self::assertSame([], $edgeSync->sync());
            self::assertSame('unterminated quoted value', $edgeSync->issues()['.env'] ?? null);
            self::assertSame($brokenContent, file_get_contents($edgeEnv));

            self::assertSame([], $edgeSync->unsync());
            self::assertSame('unterminated quoted value', $edgeSync->issues()['.env'] ?? null);
            self::assertSame($brokenContent, file_get_contents($edgeEnv));

            @unlink($edgeEnv);
            @rmdir($edgeDir);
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

    public function test_fake_enriches_transfer_and_payment_exceptions_and_composer_editor_preserves_empty_json_objects(): void
    {
        $fake = MoncashApi::fake()
            ->fakeTransfer(new \LouCov\LaravelMonCashApi\Exceptions\MoncashConnectionException('Simulated timeout'))
            ->fakePayment(new MoncashRequestException('Gateway Timeout', code: 504));

        $firstCaught = null;
        try {
            $fake->transfer(500, '50937000000', 'Payout', 'FAKE-REF-77');
            self::fail('Expected MoncashConnectionException from fakeTransfer.');
        } catch (\LouCov\LaravelMonCashApi\Exceptions\MoncashConnectionException $e) {
            $firstCaught = $e;
            self::assertFalse($e->isRetryable());
            self::assertSame('FAKE-REF-77', $e->transferReference());
        }

        // Second call using the exact same shared exception stub must NOT overwrite $firstCaught's reference.
        try {
            $fake->transfer(500, '50937000000', 'Payout', 'FAKE-REF-88');
            self::fail('Expected second MoncashConnectionException from fakeTransfer.');
        } catch (\LouCov\LaravelMonCashApi\Exceptions\MoncashConnectionException $secondCaught) {
            self::assertNotSame($firstCaught, $secondCaught);
            self::assertSame('FAKE-REF-77', $firstCaught->transferReference());
            self::assertSame('FAKE-REF-88', $secondCaught->transferReference());
        }

        try {
            $fake->payment(1000, 'ORD-FAKE-504');
            self::fail('Expected MoncashRequestException from fakePayment.');
        } catch (MoncashRequestException $e) {
            self::assertFalse($e->isRetryable());
        }

        $tmpDir = sys_get_temp_dir() . '/moncash-composer-obj-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $composerPath = $tmpDir . '/composer.json';
        file_put_contents(
            $composerPath,
            "{\n    \"name\": \"acme/demo\",\n    \"config\": {},\n    \"autoload\": {}\n}\n",
        );

        try {
            \LouCov\LaravelMonCashApi\Support\ComposerJsonEditor::registerUninstallHook($tmpDir);
            $withHook = (string) file_get_contents($composerPath);
            self::assertStringContainsString('"config": {}', $withHook);
            self::assertStringContainsString('"autoload": {}', $withHook);
            self::assertStringContainsString('pre-package-uninstall', $withHook);

            $status = \LouCov\LaravelMonCashApi\Support\ComposerJsonEditor::removeUninstallHook($tmpDir);
            self::assertSame(\LouCov\LaravelMonCashApi\Support\ComposerJsonEditor::HOOK_REMOVED, $status);

            $withoutHook = (string) file_get_contents($composerPath);
            self::assertStringContainsString('"config": {}', $withoutHook);
            self::assertStringContainsString('"autoload": {}', $withoutHook);
            self::assertStringNotContainsString('pre-package-uninstall', $withoutHook);

            self::assertSame(
                \LouCov\LaravelMonCashApi\Support\ComposerJsonEditor::HOOK_ABSENT,
                \LouCov\LaravelMonCashApi\Support\ComposerJsonEditor::removeUninstallHook($tmpDir),
            );

            \LouCov\LaravelMonCashApi\Support\ComposerJsonEditor::registerUninstallHook($tmpDir);
            chmod($composerPath, 0444);
            self::assertSame(
                \LouCov\LaravelMonCashApi\Support\ComposerJsonEditor::HOOK_FAILED,
                \LouCov\LaravelMonCashApi\Support\ComposerJsonEditor::removeUninstallHook($tmpDir),
            );
            chmod($composerPath, 0644);
        } finally {
            @chmod($composerPath, 0644);
            @unlink($composerPath);
            @rmdir($tmpDir);
        }
    }

    public function test_health_command_does_not_evict_valid_cached_token_on_transient_outage_and_env_sync_respects_custom_env_file(): void
    {
        config()->set('moncash.http.retries', 0);

        $oauthCalls = 0;
        Http::fake([
            '*/Api/oauth/token' => function () use (&$oauthCalls) {
                $oauthCalls++;

                return $oauthCalls === 1
                    ? Http::response(['access_token' => 'cached-prod-token-alive', 'expires_in' => 59], 200)
                    : Http::response('OAuth temporary outage', 503);
            },
            '*/Api/v1/PrefundedBalance' => function (\Illuminate\Http\Client\Request $request) {
                return $request->hasHeader('Authorization', 'Bearer cached-prod-token-alive')
                    ? Http::response(['balance' => ['balance' => 750.0, 'message' => 'successful']], 200)
                    : Http::response(['error' => 'invalid_token'], 401);
            },
        ]);

        // 1) Warm the shared OAuth cache with a valid token.
        self::assertSame(750.0, MoncashApi::prefundedBalance()->amount());
        self::assertSame(1, $oauthCalls);

        // 2) `moncash:health` runs during a transient OAuth 503 outage: it fails,
        //    but MUST NOT evict the still-valid cached token!
        $exit = \Illuminate\Support\Facades\Artisan::call('moncash:health', ['--json' => true]);
        self::assertSame(1, $exit);
        self::assertSame(2, $oauthCalls);

        // 3) Concurrent payment/balance operations keep working from the intact cached token.
        self::assertSame(750.0, MoncashApi::prefundedBalance()->amount());
        self::assertSame(2, $oauthCalls);

        // 4) Custom environment file (`.env.testing`) must not modify or wipe `.env` on unsync().
        $tmpDir = sys_get_temp_dir() . '/moncash-custom-env-' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0700, true);
        $mainEnv = $tmpDir . '/.env';
        $exampleEnv = $tmpDir . '/.env.example';
        $testingEnv = $tmpDir . '/.env.testing';

        $mainContent = "APP_ENV=production\nMONCASH_SANDBOX=false\nMONCASH_CLIENT_ID=prod-id\n";
        $exampleContent = "APP_ENV=local\nMONCASH_SANDBOX=true\n";
        file_put_contents($mainEnv, $mainContent);
        file_put_contents($exampleEnv, $exampleContent);
        file_put_contents($testingEnv, "APP_ENV=testing\n");

        try {
            $testingSync = new EnvFileSynchronizer($tmpDir, $testingEnv);
            $added = $testingSync->sync();

            self::assertArrayHasKey('.env.testing', $added);
            self::assertArrayNotHasKey('.env', $added);
            self::assertSame($mainContent, file_get_contents($mainEnv));

            $removed = $testingSync->unsync();
            self::assertArrayHasKey('.env.testing', $removed);
            self::assertArrayNotHasKey('.env', $removed);
            self::assertArrayNotHasKey('.env.example', $removed);
            self::assertSame($mainContent, file_get_contents($mainEnv));
            self::assertSame("APP_ENV=testing\n", file_get_contents($testingEnv));
            self::assertStringContainsString('MONCASH_SANDBOX=true', (string) file_get_contents($exampleEnv));
        } finally {
            @unlink($mainEnv);
            @unlink($exampleEnv);
            @unlink($testingEnv);
            @rmdir($tmpDir);
        }
    }
}
