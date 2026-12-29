<?php

namespace LouCov\LaravelMonCashApi\Support;

use Throwable;

/**
 * Idempotent, atomic synchronizer for the host application's .env / .env.example
 * files. Appends any MonCash environment variables that are not yet declared.
 *
 * Safety guarantees:
 *   - never overwrites an existing value
 *   - never modifies lines unrelated to the MonCash package
 *   - uses a temp-file + rename for atomic writes
 *   - uses an exclusive advisory lock to avoid races during concurrent
 *     `package:discover` / `moncash:install` runs
 *   - silently no-ops when a target file is missing or read-only
 */
final class EnvFileSynchronizer
{
    /**
     * Curated list of env variables managed by the package.
     *
     * @var list<array{key: string, default: string, required: bool}>
     */
    private const VARIABLES = [
        ['key' => 'MONCASH_SANDBOX',         'default' => 'true',  'required' => true],
        ['key' => 'MONCASH_CLIENT_ID',       'default' => '',      'required' => true],
        ['key' => 'MONCASH_SECRET_KEY',      'default' => '',      'required' => true],
        ['key' => 'MONCASH_BUSINESS_KEY',    'default' => '',      'required' => false],
        ['key' => 'MONCASH_HTTP_TIMEOUT',    'default' => '15',    'required' => false],
        ['key' => 'MONCASH_HTTP_RETRIES',    'default' => '2',     'required' => false],
        ['key' => 'MONCASH_HTTP_RETRY_WAIT', 'default' => '200',   'required' => false],
    ];

    /**
     * Additional optional env variables recognised by config/moncash.php.
     * Not seeded automatically on install, but cleaned up on uninstall.
     *
     * @var list<string>
     */
    private const EXTRA_KNOWN_KEYS = [
        'MONCASH_FORBID_SANDBOX_IN_PRODUCTION',
        'MONCASH_TOKEN_CACHE',
        'MONCASH_CACHE_STORE',
        'MONCASH_HTTP_CONNECT_TIMEOUT',
        'MONCASH_GATEWAY_TIMEZONE',
        'MONCASH_EVENTS',
    ];

    /** @var list<string> */
    private const TARGET_FILES = ['.env', '.env.example'];

    /** @var array<string, string> */
    private array $issues = [];

    /** @return array<string, string> Missing or inaccessible files from the last run. */
    public function issues(): array
    {
        return $this->issues;
    }

    /** @return list<string> */
    private function skipped(string $path, string $reason): array
    {
        $this->issues[basename($path)] = $reason;

        return [];
    }

    public function __construct(private readonly string $basePath)
    {
    }

    /**
     * Synchronize the env files. Returns, per file, the list of keys that
     * were freshly added.
     *
     * @return array<string, list<string>>
     */
    public function sync(): array
    {
        $this->issues = [];
        $report = [];

        foreach (self::TARGET_FILES as $file) {
            $path = $this->basePath . DIRECTORY_SEPARATOR . $file;
            $added = $this->syncFile($path);
            if ($added !== []) {
                $report[$file] = $added;
            }
        }

        return $report;
    }

    /**
     * Remove all MonCash environment variables from the env files.
     * Returns, per file, the list of keys that were removed.
     *
     * @return array<string, list<string>>
     */
    public function unsync(): array
    {
        $this->issues = [];
        $report = [];

        foreach (self::TARGET_FILES as $file) {
            $path    = $this->basePath . DIRECTORY_SEPARATOR . $file;
            $removed = $this->unsyncFile($path);
            if ($removed !== []) {
                $report[$file] = $removed;
            }
        }

        return $report;
    }

    /**
     * @return list<array{key: string, required: bool}>
     */
    public function requiredVariables(): array
    {
        $required = [];

        foreach (self::VARIABLES as $variable) {
            if ($variable['required']) {
                $required[] = ['key' => $variable['key'], 'required' => true];
            }
        }

        return $required;
    }

    /**
     * @return list<string> Keys removed from this file.
     */
    private function unsyncFile(string $path): array
    {
        $targetPath = $this->resolveTargetPath($path);
        if ($targetPath === null) {
            return $this->skipped($path, file_exists($path) ? 'not readable or writable' : 'missing');
        }

        // Lock a dedicated lockfile outside the target inode so concurrent
        // runs stay serialized even after atomic rename() replaces the file.
        $lockHandle = $this->acquireLock($targetPath);
        if ($lockHandle === null) {
            return $this->skipped($path, 'could not lock file');
        }

        try {
            $content = @file_get_contents($targetPath);
            if ($content === false) {
                return $this->skipped($path, 'could not read file');
            }

            $keys    = array_merge(
                array_map(fn (array $v) => $v['key'], self::VARIABLES),
                self::EXTRA_KNOWN_KEYS,
            );
            $removed = [];

            // Split preserving \r\n and \n equally.
            $lines    = preg_split('/(?<=\n)/', $content) ?: [];
            $filtered = [];

            foreach ($lines as $line) {
                $matched = false;
                foreach ($keys as $key) {
                    if (preg_match('/^[ \t]*(?:export[ \t]+)?' . preg_quote($key, '/') . '[ \t]*=/', $line)) {
                        $removed[] = $key;
                        $matched   = true;
                        break;
                    }
                }
                if (!$matched) {
                    $filtered[] = $line;
                }
            }

            if ($removed === []) {
                return [];
            }

            $newContent = implode('', $filtered);

            if (!$this->writeAtomically($targetPath, $newContent)) {
                return $this->skipped($path, 'could not replace file');
            }

            return $removed;
        } catch (Throwable) {
            return $this->skipped($path, 'file operation failed');
        } finally {
            $this->releaseLock($lockHandle);
        }
    }

    /**
     * @return list<string> Keys added to this file.
     */
    private function syncFile(string $path): array
    {
        $targetPath = $this->resolveTargetPath($path);
        if ($targetPath === null) {
            return $this->skipped($path, file_exists($path) ? 'not readable or writable' : 'missing');
        }

        // Lock a dedicated lockfile outside the target inode so concurrent
        // runs stay serialized even after atomic rename() replaces the file.
        $lockHandle = $this->acquireLock($targetPath);
        if ($lockHandle === null) {
            return $this->skipped($path, 'could not lock file');
        }

        try {
            $content = @file_get_contents($targetPath);
            if ($content === false) {
                return $this->skipped($path, 'could not read file');
            }

            $missing = $this->missingVariables($content);
            if ($missing === []) {
                return [];
            }

            $newContent = $this->appendBlock($content, $missing);

            if (!$this->writeAtomically($targetPath, $newContent)) {
                return $this->skipped($path, 'could not replace file');
            }

            return array_map(fn (array $v) => $v['key'], $missing);
        } catch (Throwable) {
            return $this->skipped($path, 'file operation failed');
        } finally {
            $this->releaseLock($lockHandle);
        }
    }

    /**
     * @return list<array{key: string, default: string, required: bool}>
     */
    private function missingVariables(string $content): array
    {
        $missing = [];

        foreach (self::VARIABLES as $variable) {
            $pattern = '/^[ \t]*(?:export[ \t]+)?' . preg_quote($variable['key'], '/') . '[ \t]*=/m';
            if (!preg_match($pattern, $content)) {
                $missing[] = $variable;
            }
        }

        return $missing;
    }

    /**
     * @param list<array{key: string, default: string, required: bool}> $variables
     */
    private function appendBlock(string $content, array $variables): string
    {
        $lines = [];

        foreach ($variables as $variable) {
            $lines[] = $this->formatAssignment($variable['key'], $variable['default']);
        }

        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $separator = $content === '' || str_ends_with($content, "\n") ? '' : $eol;

        return $content . $separator . implode($eol, $lines) . $eol;
    }

    private function formatAssignment(string $key, string $value): string
    {
        // Quote the value if it contains a space, hash, or quote so dotenv
        // parses it correctly.
        if ($value === '') {
            return $key . '=';
        }

        if (preg_match('/[\s#"\']/', $value) === 1) {
            $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
            return $key . '="' . $escaped . '"';
        }

        return $key . '=' . $value;
    }

    /**
     * Resolve symlinks (e.g. zero-downtime deployments where `current/.env`
     * points to `shared/.env`) so atomic rename updates the target file
     * instead of replacing the symlink with a regular file.
     */
    private function resolveTargetPath(string $path): ?string
    {
        $resolved = is_link($path) ? realpath($path) : $path;

        if ($resolved === false || !is_file($resolved) || !is_readable($resolved) || !is_writable($resolved)) {
            return null;
        }

        return $resolved;
    }

    /**
     * Acquire an exclusive lock on a stable lockfile whose inode is never
     * replaced by rename(), avoiding races on concurrent runs without leaving
     * lockfiles inside the host application directory.
     *
     * @return resource|null
     */
    private function acquireLock(string $targetPath): mixed
    {
        $lockPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . '.moncash-env-' . sha1($targetPath) . '.lock';

        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            return null;
        }

        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * @param resource $handle
     */
    private function releaseLock(mixed $handle): void
    {
        @flock($handle, LOCK_UN);
        @fclose($handle);
    }

    private function writeAtomically(string $path, string $content): bool
    {
        $directory = dirname($path);
        if (!is_writable($directory)) {
            return false;
        }

        try {
            $temp = tempnam($directory, '.moncash-env-');
        } catch (Throwable) {
            return false;
        }

        if ($temp === false) {
            return false;
        }

        if (@file_put_contents($temp, $content, LOCK_EX) !== strlen($content)) {
            @unlink($temp);
            return false;
        }

        // Preserve the original file mode so we don't accidentally widen
        // permissions on .env (it's often 0600).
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
    }
}
