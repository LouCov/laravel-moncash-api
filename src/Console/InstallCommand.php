<?php

namespace LouCov\LaravelMonCashApi\Console;

use Illuminate\Console\Command;
use LouCov\LaravelMonCashApi\MoncashServiceProvider;
use LouCov\LaravelMonCashApi\Support\EnvFileSynchronizer;

/**
 * Installer command that publishes the config and seeds the host
 * application's .env / .env.example files with the MonCash variables.
 *
 * Running `composer require loucov/laravel-moncash-api` already triggers
 * the same steps automatically (via `package:discover`); this command lets
 * users re-run the install or force-overwrite an existing config with --force.
 */
class InstallCommand extends Command
{
    protected $signature = 'moncash:install
                            {--force : Overwrite an existing published config file}';

    protected $description = 'Publish the MonCash config and seed the .env files with the required variables.';

    public function handle(): int
    {
        $this->components->info('Installing the MonCash API package...');

        $status = $this->call('vendor:publish', array_filter([
            '--provider' => MoncashServiceProvider::class,
            '--tag'      => 'moncash-config',
            '--force'    => $this->option('force') ? true : null,
        ], fn ($value) => $value !== null));

        if ($status !== self::SUCCESS || !is_file(config_path('moncash.php'))) {
            $this->components->error('Could not publish config/moncash.php.');

            return self::FAILURE;
        }

        $envPath = method_exists($this->laravel, 'environmentFilePath')
            ? $this->laravel->environmentFilePath()
            : null;
        $sync   = new EnvFileSynchronizer($this->laravel->basePath(), $envPath);
        $report = $sync->sync();

        $failed = false;
        foreach ($sync->issues() as $file => $reason) {
            $this->components->warn("Skipped $file ($reason).");
            $failed = $failed || $reason !== 'missing';
        }

        if ($report === [] && $sync->issues() === []) {
            $this->components->info('No new MonCash environment variables to add — your .env files are up to date.');
        } elseif ($report !== []) {
            foreach ($report as $file => $keys) {
                $this->components->info(sprintf('Added %d variable(s) to %s: %s', count($keys), $file, implode(', ', $keys)));
            }

            $required = array_column($sync->requiredVariables(), 'key');
            if ($required !== []) {
                $this->newLine();
                $this->components->warn('Remember to fill in the required values in your .env file:');
                foreach ($required as $key) {
                    $this->line('  • ' . $key);
                }
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
