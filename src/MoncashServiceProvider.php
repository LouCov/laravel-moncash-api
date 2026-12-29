<?php

namespace LouCov\LaravelMonCashApi;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use LouCov\LaravelMonCashApi\Console\HealthCommand;
use LouCov\LaravelMonCashApi\Console\InstallCommand;
use LouCov\LaravelMonCashApi\Console\UninstallCommand;
use LouCov\LaravelMonCashApi\Contracts\MoncashGateway;
use LouCov\LaravelMonCashApi\Http\MoncashClient;
use LouCov\LaravelMonCashApi\Services\PaymentService;
use LouCov\LaravelMonCashApi\Services\PrefundedService;
use LouCov\LaravelMonCashApi\Services\TransactionService;
use LouCov\LaravelMonCashApi\Services\TransferService;
use LouCov\LaravelMonCashApi\Support\Config;
use LouCov\LaravelMonCashApi\Support\EnvFileSynchronizer;
use Throwable;

class MoncashServiceProvider extends ServiceProvider
{
    private const CONFIG_PATH = __DIR__ . '/../config/moncash.php';

    public function register(): void
    {
        $this->registerConfiguration();

        $this->app->singleton(Config::class, function ($app) {
            return new Config(
                fn (): array => (array) $app['config']->get('moncash', []),
                fn (): ?string => $app->bound('env') ? (string) $app['env'] : null,
            );
        });

        $this->app->singleton(Authentication::class, function ($app) {
            return new Authentication(
                $app->make(Config::class),
                $app->make(HttpFactory::class),
                self::resolveOptional($app, CacheFactory::class),
                self::resolveOptional($app, Dispatcher::class),
            );
        });

        $this->app->singleton(MoncashClient::class, function ($app) {
            return new MoncashClient(
                $app->make(Config::class),
                $app->make(HttpFactory::class),
                $app->make(Authentication::class),
                self::resolveOptional($app, Dispatcher::class),
            );
        });

        $this->app->singleton(PaymentService::class, fn ($app) =>
            new PaymentService($app->make(MoncashClient::class)));

        $this->app->singleton(TransferService::class, fn ($app) =>
            new TransferService($app->make(MoncashClient::class)));

        $this->app->singleton(TransactionService::class, fn ($app) =>
            new TransactionService($app->make(MoncashClient::class)));

        $this->app->singleton(PrefundedService::class, fn ($app) => new PrefundedService($app->make(MoncashClient::class)));

        $this->app->singleton(MoncashApi::class, fn ($app) => new MoncashApi(
            $app->make(PaymentService::class),
            $app->make(TransferService::class),
            $app->make(TransactionService::class),
            $app->make(PrefundedService::class),
        ));

        // `'moncash'` is the facade accessor; binding MoncashGateway through
        // it ensures `MoncashApi::fake()` swaps both the facade and any
        // constructor-injected MoncashGateway in a single call.
        $this->app->singleton('moncash', fn ($app) => $app->make(MoncashApi::class));
        $this->app->alias('moncash', MoncashGateway::class);
    }

    private function registerConfiguration(): void
    {
        $repository = $this->app->make('config');
        $published = (array) $repository->get('moncash', []);

        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            // A pre-upgrade cache has already lost the original environment value.
            if (!isset($published['config_version'])) {
                $rawSandbox = getenv('MONCASH_SANDBOX');
                // Only an explicit live setting can confirm a legacy cached live configuration.
                $repository->set('moncash.legacy_sandbox', $rawSandbox === false || Config::toBool($rawSandbox, true));
            }

            return;
        }

        $defaults = require self::CONFIG_PATH;
        $merged = array_replace_recursive($defaults, $published);

        // A v3.3.0 config parsed a blank MONCASH_SANDBOX as false (live).
        // Keep custom files intact. Reject ambiguous live mode before OAuth.
        if (!isset($published['config_version']) && array_key_exists('sandbox', $published)) {
            $merged['legacy_sandbox'] = $defaults['sandbox'];
        }

        $repository->set('moncash', $merged);
    }

    public function boot(): void
    {
        if (!$this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            self::CONFIG_PATH => config_path('moncash.php'),
        ], 'moncash-config');

        $this->commands([
            InstallCommand::class,
            UninstallCommand::class,
            HealthCommand::class,
        ]);

        // After every `composer install` / `composer update` / `composer
        // dump-autoload`, Laravel runs `php artisan package:discover`.
        // We piggy-back on that to publish the config file (if absent) and
        // seed the host application's .env files — idempotently and atomically.
        if ($this->isPackageDiscoveryRun()) {
            $this->publishConfigIfAbsent();
            $this->syncEnvironmentFile();
        }
    }

    /**
     * @template T of object
     * @param  class-string<T> $abstract
     * @return T|null
     */
    private static function resolveOptional(mixed $app, string $abstract): ?object
    {
        try {
            $resolved = $app->make($abstract);

            return $resolved instanceof $abstract ? $resolved : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function writeStderr(string $message): void
    {
        $stream = \defined('STDERR') ? STDERR : @fopen('php://stderr', 'w');

        if (\is_resource($stream)) {
            @fwrite($stream, $message . PHP_EOL);
        }
    }

    /**
     * Detect whether the current Artisan invocation is `package:discover`,
     * which is the only command we want the auto-sync to react to.
     */
    private function isPackageDiscoveryRun(): bool
    {
        $argv = $_SERVER['argv'] ?? null;
        if (!\is_array($argv)) {
            return false;
        }

        foreach ($argv as $arg) {
            if ($arg === 'package:discover') {
                return true;
            }
        }

        return false;
    }

    private function publishConfigIfAbsent(): void
    {
        $destination = $this->app->configPath('moncash.php');

        if (file_exists($destination)) {
            return;
        }

        try {
            copy(self::CONFIG_PATH, $destination);
            self::writeStderr('  [moncash] Published config/moncash.php');
        } catch (Throwable) {
            // Never break `package:discover` on a file-write error.
        }
    }

    private function syncEnvironmentFile(): void
    {
        try {
            $envPath = method_exists($this->app, 'environmentFilePath')
                ? $this->app->environmentFilePath()
                : null;
            $sync   = new EnvFileSynchronizer($this->app->basePath(), $envPath);
            $report = $sync->sync();
        } catch (Throwable) {
            // Never break `package:discover` on a file-write error — the
            // user can always fall back to `php artisan moncash:install`.
            return;
        }

        if ($report === []) {
            return;
        }

        // Emit a single concise line in composer's output so the user
        // notices the new variables without cluttering CI logs.
        $summary = [];
        foreach ($report as $file => $keys) {
            $summary[] = $file . ' (' . implode(', ', $keys) . ')';
        }

        self::writeStderr('  [moncash] Seeded environment variables into ' . implode('; ', $summary));
    }

    /**
     * @return array<int, string>
     */
    public function provides(): array
    {
        return [
            Config::class,
            Authentication::class,
            MoncashClient::class,
            PaymentService::class,
            TransferService::class,
            TransactionService::class,
            PrefundedService::class,
            MoncashApi::class,
            MoncashGateway::class,
            'moncash',
        ];
    }
}
