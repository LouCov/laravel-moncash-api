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

    private const DEFAULT_ENV_FILE = '.env';
    private const EXAMPLE_ENV_FILE = '.env.example';

    /** @var array<string, string> */
    private array $issues = [];

    private readonly string $activeEnvPath;

    /** @return array<string, string> Missing or inaccessible files from the last run. */
    public function issues(): array
    {
        return $this->issues;
    }

    /** @return list<string> */
    private function skipped(string $path, string $reason): array
    {
        $this->issues[$this->displayLabel($path)] = $reason;

        return [];
    }

    public function __construct(
        private readonly string $basePath,
        ?string $environmentFilePath = null,
    ) {
        $this->activeEnvPath = $environmentFilePath !== null && trim($environmentFilePath) !== ''
            ? $environmentFilePath
            : $this->basePath . DIRECTORY_SEPARATOR . self::DEFAULT_ENV_FILE;
    }

    /**
     * Synchronize the active environment file and `.env.example`.
     * Returns, per file, the list of keys that were freshly added.
     *
     * @return array<string, list<string>>
     */
    public function sync(): array
    {
        $this->issues = [];
        $report = [];

        foreach ($this->targetPaths(includeExampleAlways: true) as $path) {
            $added = $this->syncFile($path);
            if ($added !== []) {
                $report[$this->displayLabel($path)] = $added;
            }
        }

        return $report;
    }

    /**
     * Remove all MonCash environment variables from the active environment file
     * (and `.env.example` only when targeting the default `.env` file, so
     * running `moncash:uninstall --env=testing` never touches `.env` or `.env.example`).
     *
     * @return array<string, list<string>>
     */
    public function unsync(): array
    {
        $this->issues = [];
        $report = [];

        foreach ($this->targetPaths(includeExampleAlways: false) as $path) {
            $removed = $this->unsyncFile($path);
            if ($removed !== []) {
                $report[$this->displayLabel($path)] = $removed;
            }
        }

        return $report;
    }

    /**
     * @return list<string>
     */
    private function targetPaths(bool $includeExampleAlways): array
    {
        $defaultEnvPath = $this->basePath . DIRECTORY_SEPARATOR . self::DEFAULT_ENV_FILE;
        $examplePath    = $this->basePath . DIRECTORY_SEPARATOR . self::EXAMPLE_ENV_FILE;
        $isDefaultEnv   = $this->activeEnvPath === $defaultEnvPath;

        $paths = [$this->activeEnvPath];

        if (($includeExampleAlways || $isDefaultEnv) && $this->activeEnvPath !== $examplePath) {
            $paths[] = $examplePath;
        }

        return $paths;
    }

    private function displayLabel(string $path): string
    {
        $prefix = rtrim($this->basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($path, $prefix)
            ? substr($path, strlen($prefix))
            : $path;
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

            // Split preserving \r\n and \n equally, and track multiline quoted
            // values so removing `MONCASH_*="line1\nline2"` never leaves orphan
            // lines (and multiline values of unrelated keys are kept intact).
            $lines             = preg_split('/(?<=\n)/', $content) ?: [];
            $filtered          = [];
            $activeQuote       = null;
            $skippingMultiline = false;
            $escaped           = false;

            foreach ($lines as $line) {
                if ($activeQuote !== null) {
                    if (!$skippingMultiline) {
                        $filtered[] = $line;
                    }

                    if (self::hasClosingQuote($line, $activeQuote, $escaped)) {
                        $activeQuote       = null;
                        $skippingMultiline = false;
                        $escaped           = false;
                    }

                    continue;
                }

                $matched    = false;
                $matchedRhs = '';
                foreach ($keys as $key) {
                    if (preg_match(self::assignmentPattern($key), $line, $m) === 1) {
                        $removed[]  = $key;
                        $matched    = true;
                        $matchedRhs = $m[1];
                        break;
                    }
                }

                if ($matched) {
                    $unclosed = self::detectUnclosedQuote($matchedRhs, $escaped);
                    if ($unclosed !== null) {
                        $activeQuote       = $unclosed;
                        $skippingMultiline = true;
                    }

                    continue;
                }

                $filtered[] = $line;

                if (preg_match(self::ANY_ASSIGNMENT_PATTERN, $line, $m) === 1) {
                    $unclosed = self::detectUnclosedQuote($m[1], $escaped);
                    if ($unclosed !== null) {
                        $activeQuote       = $unclosed;
                        $skippingMultiline = false;
                    }
                }
            }

            if ($activeQuote !== null) {
                return $this->skipped($path, 'unterminated quoted value');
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

            $unterminated = false;
            $missing = $this->missingVariables($content, $unterminated);
            if ($unterminated) {
                return $this->skipped($path, 'unterminated quoted value');
            }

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

    private const ANY_ASSIGNMENT_PATTERN = '/^[ \t]*(?:export[ \t]+)?(?:"[A-Za-z_][A-Za-z0-9_.]*"|\'[A-Za-z_][A-Za-z0-9_.]*\'|[A-Za-z_][A-Za-z0-9_.]*)[ \t]*=(.*)$/s';

    /**
     * @return list<array{key: string, default: string, required: bool}>
     */
    private function missingVariables(string $content, bool &$unterminated = false): array
    {
        $lines       = preg_split('/(?<=\n)/', $content) ?: [];
        $activeQuote = null;
        $escaped     = false;
        $declared    = [];

        foreach ($lines as $line) {
            if ($activeQuote !== null) {
                if (self::hasClosingQuote($line, $activeQuote, $escaped)) {
                    $activeQuote = null;
                    $escaped     = false;
                }

                continue;
            }

            $rhs = null;
            foreach (self::VARIABLES as $variable) {
                if (preg_match(self::assignmentPattern($variable['key']), $line, $m) === 1) {
                    $declared[$variable['key']] = true;
                    $rhs = $m[1];
                    break;
                }
            }

            if ($rhs === null && preg_match(self::ANY_ASSIGNMENT_PATTERN, $line, $m) === 1) {
                $rhs = $m[1];
            }

            if ($rhs !== null) {
                $unclosed = self::detectUnclosedQuote($rhs, $escaped);
                if ($unclosed !== null) {
                    $activeQuote = $unclosed;
                }
            }
        }

        if ($activeQuote !== null) {
            $unterminated = true;

            return [];
        }

        $missing = [];
        foreach (self::VARIABLES as $variable) {
            if (!isset($declared[$variable['key']])) {
                $missing[] = $variable;
            }
        }

        return $missing;
    }

    private static function assignmentPattern(string $key): string
    {
        $quoted = preg_quote($key, '/');

        return '/^[ \t]*(?:export[ \t]+)?(?:"' . $quoted . '"|\'' . $quoted . '\'|' . $quoted . ')[ \t]*=(.*)$/s';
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

    private static function detectUnclosedQuote(string $rhs, bool &$escaped): ?string
    {
        $trimmed = ltrim($rhs, " \t");
        if ($trimmed === '') {
            return null;
        }

        $quote = $trimmed[0];
        // Match vlucas/phpdotenv: only `"` and `'` enter a multiline quoted state.
        if ($quote !== '"' && $quote !== '\'') {
            return null;
        }

        $escaped = false;

        return self::hasClosingQuote(substr($trimmed, 1), $quote, $escaped) ? null : $quote;
    }

    private static function hasClosingQuote(string $segment, string $quote, bool &$escaped): bool
    {
        $supportsEscapes = $quote !== '\'';
        $length = strlen($segment);

        for ($i = 0; $i < $length; $i++) {
            $ch = $segment[$i];

            if ($supportsEscapes && $escaped) {
                $escaped = false;
                continue;
            }

            if ($supportsEscapes && $ch === '\\') {
                $escaped = true;
                continue;
            }

            if ($ch === $quote) {
                return true;
            }
        }

        return false;
    }
}
