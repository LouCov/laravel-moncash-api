<?php

namespace LouCov\LaravelMonCashApi\Support;

use stdClass;
use Throwable;

/**
 * Reads and writes the host application's composer.json to register (or
 * remove) the pre-package-uninstall Composer script that triggers automatic
 * cleanup when the package is removed.
 *
 * Uses `associative: false` (`stdClass`) so empty JSON objects (`{}`) such as
 * `"config": {}` or `"autoload": {}` are never turned into JSON arrays (`[]`).
 */
final class ComposerJsonEditor
{
    public const HOOK_REMOVED = 'removed';
    public const HOOK_ABSENT = 'absent';
    public const HOOK_FAILED = 'failed';

    private const SCRIPT_EVENT = 'pre-package-uninstall';
    private const SCRIPT_ENTRY = 'LouCov\\LaravelMonCashApi\\ComposerScripts::prePackageUninstall';

    /**
     * Add the uninstall hook to the host's composer.json if not already present.
     */
    public static function registerUninstallHook(string $basePath): void
    {
        self::edit($basePath, static function (stdClass $data): bool {
            $scripts = $data->scripts ?? null;
            if ($scripts !== null && !$scripts instanceof stdClass) {
                return false;
            }

            $rawExisting = $scripts instanceof stdClass ? ($scripts->{self::SCRIPT_EVENT} ?? null) : null;
            $existing = is_array($rawExisting)
                ? $rawExisting
                : (is_string($rawExisting) ? [$rawExisting] : []);

            if (in_array(self::SCRIPT_ENTRY, $existing, true)) {
                return false; // already registered — no-op
            }

            $existing[] = self::SCRIPT_ENTRY;

            if (!$scripts instanceof stdClass) {
                $scripts = new stdClass();
                $data->scripts = $scripts;
            }

            $scripts->{self::SCRIPT_EVENT} = array_values($existing);

            return true;
        });
    }

    /**
     * Remove the uninstall hook from the host's composer.json.
     * Called by ComposerScripts during the actual pre-package-uninstall run
     * and by `php artisan moncash:uninstall`.
     *
     * @return self::HOOK_*
     */
    public static function removeUninstallHook(string $basePath): string
    {
        $removed = false;

        $ok = self::edit($basePath, static function (stdClass $data) use (&$removed): bool {
            $scripts = $data->scripts ?? null;
            if (!$scripts instanceof stdClass || !property_exists($scripts, self::SCRIPT_EVENT)) {
                return false;
            }

            $rawExisting = $scripts->{self::SCRIPT_EVENT};
            $existing = is_array($rawExisting)
                ? $rawExisting
                : (is_string($rawExisting) ? [$rawExisting] : []);

            $filtered = array_values(array_filter(
                $existing,
                static fn (mixed $entry): bool => $entry !== self::SCRIPT_ENTRY,
            ));

            if (count($filtered) === count($existing)) {
                return false; // nothing to remove — no-op
            }

            $removed = true;

            if ($filtered === []) {
                unset($scripts->{self::SCRIPT_EVENT});
                if (get_object_vars($scripts) === []) {
                    unset($data->scripts);
                }
            } else {
                $scripts->{self::SCRIPT_EVENT} = $filtered;
            }

            return true;
        });

        if (!$ok) {
            return self::HOOK_FAILED;
        }

        return $removed ? self::HOOK_REMOVED : self::HOOK_ABSENT;
    }

    /**
     * Read → transform → write the host's composer.json atomically.
     *
     * @param  callable(stdClass): bool $transform Returns true when `$data` was mutated.
     * @return bool                     False when the file exists/should be edited but could not be read, decoded or written.
     */
    private static function edit(string $basePath, callable $transform): bool
    {
        $path = $basePath . DIRECTORY_SEPARATOR . 'composer.json';

        if (!is_file($path)) {
            return true;
        }

        if (!is_readable($path)) {
            return false;
        }

        try {
            $raw = file_get_contents($path);
            if ($raw === false) {
                return false;
            }

            $data = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
            if (!$data instanceof stdClass) {
                return false;
            }

            if (!$transform($data)) {
                return true; // nothing changed
            }

            if (!is_writable($path)) {
                return false;
            }

            $json = json_encode(
                $data,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );

            $directory = dirname($path);
            if (!is_writable($directory)) {
                return false;
            }

            $temp = tempnam($directory, '.composer-moncash-');
            if ($temp === false) {
                return false;
            }

            $payload = $json . PHP_EOL;
            if (@file_put_contents($temp, $payload, LOCK_EX) !== strlen($payload)) {
                @unlink($temp);
                return false;
            }

            // Preserve original permissions.
            $perms = @fileperms($path);
            if ($perms === false || !@chmod($temp, $perms & 0777)) {
                @unlink($temp);
                return false;
            }

            if (!@rename($temp, $path)) {
                @unlink($temp);
                return false;
            }

            return true;
        } catch (Throwable) {
            // Never crash the caller — best-effort only.
            return false;
        }
    }
}
