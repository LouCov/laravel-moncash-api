<?php

namespace LouCov\LaravelMonCashApi;

use LouCov\LaravelMonCashApi\Support\ComposerJsonEditor;
use Throwable;

/**
 * Static handler retained for host applications that still have the legacy
 * `pre-package-uninstall` Composer script registered in composer.json.
 *
 * Uninstalling the package via Composer never deletes `config/moncash.php`
 * or `.env` entries automatically; run `php artisan moncash:uninstall`
 * explicitly if you want to remove them.
 */
final class ComposerScripts
{
    private const PACKAGE_NAME = 'loucov/laravel-moncash-api';

    /**
     * Composer fires this before removing any package when the legacy hook
     * is present in composer.json. Only the hook entry itself is removed;
     * host configuration and environment variables are preserved.
     */
    public static function prePackageUninstall(mixed $event): void
    {
        try {
            $packageName = $event->getOperation()->getPackage()->getName();
        } catch (Throwable) {
            return;
        }

        if ($packageName !== self::PACKAGE_NAME) {
            return;
        }

        $root = self::projectRoot($event);
        if ($root === null) {
            return;
        }

        self::removeComposerHook($root);
        self::stderr('[moncash] Preserved config/moncash.php and .env variables. Run `php artisan moncash:uninstall` beforehand if you want to remove them.');
    }

    private static function removeComposerHook(string $root): void
    {
        try {
            ComposerJsonEditor::removeUninstallHook($root);
        } catch (Throwable) {
        }
    }

    /**
     * Resolve the Laravel project root.
     *
     * Prefers the Composer-provided vendor-dir (accurate, no guessing), then
     * falls back to walking up from __DIR__ (works when called outside of a
     * Composer event context).
     */
    private static function projectRoot(mixed $event = null): ?string
    {
        if ($event !== null) {
            try {
                $vendorDir = $event->getComposer()->getConfig()->get('vendor-dir');
                if (is_string($vendorDir) && $vendorDir !== '') {
                    return dirname($vendorDir);
                }
            } catch (Throwable) {
                // Fall through to the directory-walk approach.
            }
        }

        $dir = __DIR__;
        for ($i = 0; $i < 6; $i++) {
            $dir = dirname($dir);
            if (is_file($dir . DIRECTORY_SEPARATOR . 'artisan')) {
                return $dir;
            }
        }

        return null;
    }

    private static function stderr(string $message): void
    {
        $stream = defined('STDERR') ? STDERR : @fopen('php://stderr', 'w');

        if (is_resource($stream)) {
            @fwrite($stream, '  ' . $message . PHP_EOL);
        }
    }
}
