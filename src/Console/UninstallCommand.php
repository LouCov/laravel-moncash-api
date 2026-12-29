<?php

namespace LouCov\LaravelMonCashApi\Console;

use Illuminate\Console\Command;
use LouCov\LaravelMonCashApi\Support\ComposerJsonEditor;
use LouCov\LaravelMonCashApi\Support\EnvFileSynchronizer;

/**
 * Explicit opt-in uninstall command.
 *
 * `composer remove loucov/laravel-moncash-api` preserves your published
 * config and `.env` variables. Run this command beforehand only if you
 * intentionally want to remove them (along with any legacy Composer hook).
 */
class UninstallCommand extends Command
{
    protected $signature = 'moncash:uninstall';

    protected $description = 'Remove the published MonCash config and environment variables, and deregister the Composer uninstall hook.';

    public function handle(): int
    {
        $this->components->info('Uninstalling the MonCash API package...');

        $failed = false;

        // 1. Remove published config.
        $config = config_path('moncash.php');
        if (file_exists($config) || is_link($config)) {
            if (@unlink($config) && !file_exists($config) && !is_link($config)) {
                $this->components->info('Removed config/moncash.php');
            } else {
                $this->components->error('Could not remove config/moncash.php.');
                $failed = true;
            }
        } else {
            $this->components->warn('config/moncash.php not found — already removed or never published.');
        }

        // 2. Remove environment variables.
        $envPath = method_exists($this->laravel, 'environmentFilePath')
            ? $this->laravel->environmentFilePath()
            : null;
        $sync   = new EnvFileSynchronizer($this->laravel->basePath(), $envPath);
        $report = $sync->unsync();

        foreach ($sync->issues() as $file => $reason) {
            $this->components->warn("Skipped $file ($reason).");
            $failed = $failed || $reason !== 'missing';
        }

        if ($report === [] && $sync->issues() === []) {
            $this->components->warn('No MonCash variables found in .env files — already clean.');
        } else {
            foreach ($report as $file => $keys) {
                $this->components->info(sprintf(
                    'Removed %d variable(s) from %s: %s',
                    count($keys),
                    $file,
                    implode(', ', $keys),
                ));
            }
        }

        // 3. Remove the Composer hook so composer.json is left clean.
        $hookStatus = ComposerJsonEditor::removeUninstallHook($this->laravel->basePath());
        if ($hookStatus === ComposerJsonEditor::HOOK_REMOVED) {
            $this->components->info('Removed pre-package-uninstall hook from composer.json.');
        } elseif ($hookStatus === ComposerJsonEditor::HOOK_ABSENT) {
            $this->components->warn('No pre-package-uninstall hook found in composer.json — already clean.');
        } else {
            $this->components->error('Could not update composer.json to remove pre-package-uninstall hook.');
            $failed = true;
        }

        if ($failed) {
            return self::FAILURE;
        }

        $this->newLine();
        $this->components->info('You can now safely run: composer remove loucov/laravel-moncash-api');

        return self::SUCCESS;
    }
}
