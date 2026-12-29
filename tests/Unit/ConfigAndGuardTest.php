<?php

namespace LouCov\LaravelMonCashApi\Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashException;
use LouCov\LaravelMonCashApi\Models\Order;
use LouCov\LaravelMonCashApi\Models\Receiver;
use LouCov\LaravelMonCashApi\MoncashServiceProvider;
use LouCov\LaravelMonCashApi\Support\Config;
use LouCov\LaravelMonCashApi\Support\Guard;
use PHPUnit\Framework\TestCase;

final class ConfigAndGuardTest extends TestCase
{
    public function test_sandbox_flag_parses_boolean_strings_safely(): void
    {
        $base = require __DIR__ . '/../../config/moncash.php';

        foreach ([false, 'false', 'FALSE', '0', 'off', 'no'] as $falsy) {
            $cfg = new Config(array_replace($base, ['sandbox' => $falsy]));
            self::assertFalse($cfg->isSandbox(), 'Expected false for ' . var_export($falsy, true));
            self::assertSame('live', $cfg->environmentName());
        }

        foreach ([true, 'true', 'TRUE', '1', 'on', 'yes', '', '   ', null, 'invalid-bool'] as $truthyOrUnset) {
            $cfg = new Config(array_replace($base, ['sandbox' => $truthyOrUnset]));
            self::assertTrue($cfg->isSandbox(), 'Expected true for ' . var_export($truthyOrUnset, true));
            self::assertSame('sandbox', $cfg->environmentName());
        }

        self::assertTrue(Config::toBool('', true));
        self::assertFalse(Config::toBool('', false));

        // Published config/moncash.php must remain completely standalone (no package class references).
        $configSource = (string) file_get_contents(__DIR__ . '/../../config/moncash.php');
        self::assertStringNotContainsString('LouCov\\', $configSource);
        self::assertIsBool($base['sandbox']);
        self::assertIsBool($base['token_cache']['enabled']);
        self::assertIsBool($base['events']);
    }

    public function test_production_guard_blocks_sandbox_when_enabled(): void
    {
        $base = require __DIR__ . '/../../config/moncash.php';
        $raw = array_replace($base, [
            'sandbox' => true,
            'forbid_sandbox_in_production' => true,
        ]);

        (new Config($raw, 'local'))->assertEnvironmentIsAllowed();
        (new Config(array_replace($raw, ['sandbox' => false]), 'production'))->assertEnvironmentIsAllowed();

        $this->expectException(MoncashException::class);
        (new Config($raw, 'production'))->assertEnvironmentIsAllowed();
    }

    public function test_ambiguous_legacy_live_config_is_blocked(): void
    {
        $config = new Config([
            'sandbox' => false,
            'legacy_sandbox' => true,
        ]);

        self::assertTrue($config->needsSandboxMigration());
        $this->expectException(MoncashException::class);
        $config->assertEnvironmentIsAllowed();
    }

    public function test_cached_legacy_live_mode_needs_explicit_system_confirmation(): void
    {
        $previous = getenv('MONCASH_SANDBOX');
        $repository = new Repository();
        $app = $this->createStub(Application::class);
        $app->method('configurationIsCached')->willReturn(true);
        $app->method('make')->willReturn($repository);
        $provider = new MoncashServiceProvider($app);

        try {
            foreach ([null, '', '  ', 'invalid', 'true', '1', 'yes', 'false', '0', 'off', 'no'] as $setting) {
                putenv($setting === null ? 'MONCASH_SANDBOX' : "MONCASH_SANDBOX=$setting");
                $repository->set('moncash', ['sandbox' => false]);
                $provider->register();
                $config = new Config($repository->get('moncash'));
                self::assertSame(
                    !in_array($setting, ['false', '0', 'off', 'no'], true),
                    $config->needsSandboxMigration(),
                    var_export($setting, true),
                );
            }

            putenv('MONCASH_SANDBOX=true');
            $repository->set('moncash', ['sandbox' => true]);
            $provider->register();
            self::assertFalse((new Config($repository->get('moncash')))->needsSandboxMigration());
        } finally {
            putenv($previous === false ? 'MONCASH_SANDBOX' : "MONCASH_SANDBOX=$previous");
        }
    }

    public function test_gateway_bases_require_https_and_a_valid_host(): void
    {
        $base = require __DIR__ . '/../../config/moncash.php';
        foreach (['sandbox' => true, 'live' => false] as $environment => $sandbox) {
            $base['sandbox'] = $sandbox;
            foreach (['api' => 'apiBaseUrl', 'redirect' => 'redirectPrefix'] as $key => $method) {
                foreach (['http://example.test/Api', 'https:///Api', 'https://user:pass@example.test', 'https://example.test?x=1', 'https://example.test/#x'] as $url) {
                    $base['endpoints'][$environment][$key] = $url;
                    try {
                        (new Config($base))->$method();
                        self::fail("Invalid $environment $key accepted.");
                    } catch (MoncashException $e) {
                        self::assertStringNotContainsString($url, $e->getMessage());
                    }
                }
            }
            $base['endpoints'][$environment]['api'] = 'https://api.example.test:8443/Api/';
            self::assertSame('https://api.example.test:8443/Api', (new Config($base))->apiBaseUrl());
        }

        $freshBase = require __DIR__ . '/../../config/moncash.php';
        $validCustomRedirect = $freshBase;
        $validCustomRedirect['paths']['redirect'] = '/Payment/Redirect?channel=web&token=';
        self::assertStringEndsWith('/Payment/Redirect?channel=web&token=', (new Config($validCustomRedirect))->redirectPrefix());

        foreach (['/Payment/Redirect', '/Payment/Redirect?token=preset', '/Payment/Redirect#frag?token='] as $badRedirectPath) {
            $invalidRedirect = $freshBase;
            $invalidRedirect['paths']['redirect'] = $badRedirectPath;
            try {
                (new Config($invalidRedirect))->redirectPrefix();
                self::fail("Expected invalid redirect path `$badRedirectPath` to be rejected.");
            } catch (MoncashException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_token_cache_key_isolates_environment_and_hashes_client_id(): void
    {
        $base = require __DIR__ . '/../../config/moncash.php';
        $base['credentials']['client_id'] = 'sensitive-client-id';

        $sandbox = new Config(array_replace($base, ['sandbox' => true]));
        $live = new Config(array_replace($base, ['sandbox' => false]));

        self::assertNotSame($sandbox->tokenCacheKey(), $live->tokenCacheKey());
        self::assertStringNotContainsString('sensitive-client-id', $sandbox->tokenCacheKey());

        $alternateHost = $base;
        $alternateHost['sandbox'] = true;
        $alternateHost['endpoints']['sandbox']['api'] = 'https://alt-sandbox.moncash.example.test/Api';
        $altSandbox = new Config($alternateHost);

        self::assertNotSame($sandbox->tokenCacheKey(), $altSandbox->tokenCacheKey());

        foreach (['client_id' => 'clientId', 'secret_key' => 'secretKey'] as $credKey => $getter) {
            $whitespaceCreds = $base;
            $whitespaceCreds['credentials'][$credKey] = '   ';
            try {
                (new Config($whitespaceCreds))->$getter();
                self::fail("Expected whitespace-only `$credKey` to be rejected.");
            } catch (MoncashException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_guard_validates_identifiers_and_whole_amounts(): void
    {
        self::assertSame('ORD-2026-001', Guard::identifier('ORD-2026-001', 'Order id'));

        self::assertSame('50937000000', Guard::normalizePhone('+509-3700-0000'));
        self::assertSame('50937000000', Guard::normalizePhone('37000000'));
        self::assertSame('50937000000', Guard::normalizePhone('0050937000000'));
        self::assertNotSame(Guard::normalizePhone('50937000000'), Guard::normalizePhone('50237000000'));

        self::assertSame(1500, Guard::wholeAmount(1500));
        self::assertSame(1500, Guard::wholeAmount(1500.0));
        self::assertSame(1500, Guard::wholeAmount('1500'));
        self::assertSame(1500, Guard::wholeAmount(' 1500.00 '));
        self::assertSame(500, Guard::wholeAmount('00500'));
        self::assertSame(0, Guard::wholeAmount('000'));

        self::assertNull(Guard::wholeAmount(1500.5));
        self::assertNull(Guard::wholeAmount('1500.50'));
        self::assertNull(Guard::wholeAmount('99999999999999999999999'));
        self::assertNull(Guard::wholeAmount('-99999999999999999999999'));
        self::assertNull(Guard::wholeAmount(1e20));
        self::assertNull(Guard::wholeAmount((float) PHP_INT_MAX));
        self::assertNull(Guard::wholeAmount(NAN));
        self::assertNull(Guard::wholeAmount(INF));
        self::assertNull(Guard::wholeAmount('abc'));
        self::assertNull(Guard::wholeAmount(null));
    }

    public function test_guard_rejects_control_characters_and_oversized_identifiers(): void
    {
        try {
            Guard::identifier("ORD-1\nORD-2", 'Order id');
            self::fail('Expected InvalidArgumentException for control character.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        Guard::identifier(str_repeat('A', 129), 'Order id');
    }

    public function test_order_from_amount_rejects_cents_and_non_positive_values(): void
    {
        $order = Order::fromAmount('2500.00', 'ORD-42');
        self::assertSame(['amount' => 2500, 'orderId' => 'ORD-42'], $order->toArray());

        foreach ([
            fn () => Order::fromAmount('2500.25', 'ORD-42'),
            fn () => new Order(150.99, 'ORD-42'),
            fn () => new Order(true, 'ORD-42'),
            fn () => new Order(0, 'ORD-42'),
            fn () => new Order(500, ' ORD-42'),
            fn () => new Order(500, 'ORD-42 '),
        ] as $invalidCall) {
            try {
                $invalidCall();
                self::fail('Expected InvalidArgumentException for invalid order amount.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_receiver_validates_phone_description_and_reference(): void
    {
        $auto = new Receiver(500, '50937000000', 'Refund');
        self::assertSame(500, $auto->amount);
        self::assertNotSame('', $auto->reference);
        self::assertSame($auto->reference, $auto->toArray()['reference']);

        $other = new Receiver(500, '50937000000', 'Refund');
        self::assertNotSame($auto->reference, $other->reference);

        $explicit = Receiver::fromAmount('500.00', '+509 37 00-00-00', 'Payout', 'PAYOUT-42');
        self::assertSame([
            'amount'    => 500,
            'receiver'  => '+509 37 00-00-00',
            'desc'      => 'Payout',
            'reference' => 'PAYOUT-42',
        ], $explicit->toArray());

        foreach ([
            fn () => Receiver::fromAmount(150.99, '50937000000', 'Payout', 'REF-1'),
            fn () => Receiver::fromAmount('150.99', '50937000000', 'Payout', 'REF-1'),
            fn () => new Receiver(150.99, '50937000000', 'Payout', 'REF-1'),
            fn () => new Receiver(true, '50937000000', 'Payout', 'REF-1'),
            fn () => new Receiver(500, '50937000000', 'Payout', ' REF-42 '),
            fn () => new Receiver(500, 'not-a-phone', 'Refund'),
            fn () => new Receiver(500, '509-xxxx-xxxx', 'Refund'),
            fn () => new Receiver(500, '1234567', 'Refund'),
            fn () => new Receiver(500, '50937000000', str_repeat('x', 256)),
            fn () => new Receiver(500, '50937000000', 'Refund', ''),
            fn () => new Receiver(500, '50937000000', 'Refund', '   '),
            fn () => new Receiver(500, '50937000000', 'Refund', str_repeat('R', 65)),
        ] as $invalidCall) {
            try {
                $invalidCall();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_gateway_timezone_validation_and_live_closure_resolution(): void
    {
        $base = require __DIR__ . '/../../config/moncash.php';

        self::assertNull((new Config(array_replace($base, ['gateway_timezone' => null])))->gatewayTimezone());
        self::assertNull((new Config(array_replace($base, ['gateway_timezone' => '   '])))->gatewayTimezone());
        self::assertSame(
            'America/Port-au-Prince',
            (new Config(array_replace($base, ['gateway_timezone' => ' America/Port-au-Prince '])))->gatewayTimezone(),
        );

        foreach (['Invalid/Timezone', ['UTC']] as $badTimezone) {
            try {
                (new Config(array_replace($base, ['gateway_timezone' => $badTimezone])))->gatewayTimezone();
                self::fail('Expected invalid gateway_timezone to throw MoncashException.');
            } catch (MoncashException) {
                $this->addToAssertionCount(1);
            }
        }

        $dynamic = $base;
        $env = 'local';
        $liveConfig = new Config(
            static function () use (&$dynamic): array {
                return $dynamic;
            },
            static function () use (&$env): string {
                return $env;
            },
        );

        self::assertTrue($liveConfig->isSandbox());
        $dynamic['sandbox'] = false;
        self::assertFalse($liveConfig->isSandbox());

        $dynamic['sandbox'] = true;
        $dynamic['forbid_sandbox_in_production'] = true;
        $liveConfig->assertEnvironmentIsAllowed();

        $env = 'production';
        $this->expectException(MoncashException::class);
        $liveConfig->assertEnvironmentIsAllowed();
    }
}
