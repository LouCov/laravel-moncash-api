<?php

namespace LouCov\LaravelMonCashApi\Tests;

use LouCov\LaravelMonCashApi\Facades\MoncashApi;
use LouCov\LaravelMonCashApi\MoncashServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            MoncashServiceProvider::class,
        ];
    }

    protected function getPackageAliases($app): array
    {
        return [
            'MoncashApi' => MoncashApi::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('moncash.sandbox', true);
        $app['config']->set('moncash.credentials.client_id', 'test-client-id');
        $app['config']->set('moncash.credentials.secret_key', 'test-secret-key');
        $app['config']->set('moncash.http.retry_wait', 0);
    }
}
