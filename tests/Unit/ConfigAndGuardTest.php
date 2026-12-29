<?php

namespace LouCov\LaravelMonCashApi\Tests\Unit;

use InvalidArgumentException;
use LouCov\LaravelMonCashApi\Exceptions\MoncashException;
use LouCov\LaravelMonCashApi\Models\Order;
use LouCov\LaravelMonCashApi\Models\Receiver;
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

        foreach ([true, 'true', 'TRUE', '1', 'on', 'yes'] as $truthy) {
            $cfg = new Config(array_replace($base, ['sandbox' => $truthy]));
            self::assertTrue($cfg->isSandbox(), 'Expected true for ' . var_export($truthy, true));
            self::assertSame('sandbox', $cfg->environmentName());
        }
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

    public function test_token_cache_key_isolates_environment_and_hashes_client_id(): void
    {
        $base = require __DIR__ . '/../../config/moncash.php';
        $base['credentials']['client_id'] = 'sensitive-client-id';

        $sandbox = new Config(array_replace($base, ['sandbox' => true]));
        $live = new Config(array_replace($base, ['sandbox' => false]));

        self::assertNotSame($sandbox->tokenCacheKey(), $live->tokenCacheKey());
        self::assertStringNotContainsString('sensitive-client-id', $sandbox->tokenCacheKey());
    }

    public function test_guard_validates_identifiers_and_whole_amounts(): void
    {
        self::assertSame('ORD-2026-001', Guard::identifier('ORD-2026-001', 'Order id'));

        self::assertSame(1500, Guard::wholeAmount(1500));
        self::assertSame(1500, Guard::wholeAmount(1500.0));
        self::assertSame(1500, Guard::wholeAmount('1500'));
        self::assertSame(1500, Guard::wholeAmount(' 1500.00 '));

        self::assertNull(Guard::wholeAmount(1500.5));
        self::assertNull(Guard::wholeAmount('1500.50'));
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

        try {
            Order::fromAmount('2500.25', 'ORD-42');
            self::fail('Expected InvalidArgumentException for fractional HTG.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        Order::fromAmount(0, 'ORD-42');
    }

    public function test_receiver_validates_phone_and_description_length(): void
    {
        $receiver = new Receiver(500, '50937000000', 'Refund');
        self::assertSame(500, $receiver->amount);

        $this->expectException(InvalidArgumentException::class);
        new Receiver(500, '50937000000', str_repeat('x', 256));
    }
}
