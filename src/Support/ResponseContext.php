<?php

namespace LouCov\LaravelMonCashApi\Support;

use Illuminate\Http\Client\Response;

/**
 * Builds a safe, loggable summary of a MonCash HTTP response.
 *
 * - JSON bodies are returned as an array with secrets redacted (including
 *   camelCase and kebab-case variants) and phone numbers partially masked.
 * - Inline bearer/basic headers, JWTs, query-string secrets and bare
 *   `key=value` / `key: value` secret pairs are scrubbed.
 * - Non-JSON bodies (e.g. an HTML error page from the gateway's servlet
 *   container) are reduced to a short, tag-free excerpt so diagnostics are
 *   not lost without leaking a full HTML page or embedded tokens into logs.
 */
final class ResponseContext
{
    public const EXCERPT_LENGTH = 300;

    private const SENSITIVE_KEYS = [
        'access_token',
        'refresh_token',
        'id_token',
        'payment_token',
        'token',
        'client_id',
        'client_secret',
        'business_key',
        'api_key',
        'private_key',
        'secret',
        'secret_key',
        'password',
        'authorization',
    ];

    private const COMPACT_SENSITIVE_KEYS = [
        'accesstoken',
        'refreshtoken',
        'idtoken',
        'paymenttoken',
        'token',
        'clientid',
        'clientsecret',
        'businesskey',
        'apikey',
        'privatekey',
        'secret',
        'secretkey',
        'password',
        'authorization',
    ];

    private const SENSITIVE_KEY_SUFFIXES = [
        '_token',
        '_secret',
        '_secret_key',
        '_api_key',
        '_private_key',
        '_business_key',
        '_client_id',
        '_client_secret',
        '_password',
    ];

    private const SECRET_KEY_PATTERN = '(?:[A-Za-z0-9]+[-_])*(?:access[-_]?token|refresh[-_]?token|id[-_]?token|payment[-_]?token|client[-_]?id|client[-_]?secret|business[-_]?key|api[-_]?key|private[-_]?key|secret[-_]?key|secret|token|password|authorization)';

    private const PHONE_KEYS = [
        'payer',
        'receiver',
        'account',
        'phone',
        'msisdn',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function fromResponse(#[\SensitiveParameter] Response $response): array
    {
        $decoded = json_decode($response->body(), true);

        if (is_array($decoded)) {
            return self::redact($decoded);
        }

        return [
            'http_status'  => $response->status(),
            'content_type' => self::sanitizeText($response->header('Content-Type')) ?: null,
            'body_excerpt' => self::excerpt($response->body()),
        ];
    }

    /**
     * @param  array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function redact(#[\SensitiveParameter] array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $normalized = self::normalizeKey($key);

                if (self::isSensitiveKey($normalized)) {
                    $data[$key] = '[REDACTED]';

                    continue;
                }

                if (in_array($normalized, self::PHONE_KEYS, true) && (is_string($value) || is_int($value))) {
                    $data[$key] = self::maskPhone((string) $value);

                    continue;
                }
            }

            if (is_array($value)) {
                $data[$key] = self::redact($value);

                continue;
            }

            if (is_string($value)) {
                $data[$key] = self::sanitizeText($value);
            }
        }

        return $data;
    }

    public static function excerpt(#[\SensitiveParameter] string $body): string
    {
        // Drop <script>/<style> contents, then every remaining tag.
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $body) ?? $body;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        $text = self::sanitizeText($text);

        return mb_strlen($text) > self::EXCERPT_LENGTH
            ? mb_substr($text, 0, self::EXCERPT_LENGTH) . '…'
            : $text;
    }

    /**
     * Scrub inline authorization headers, JWT tokens, query-string secrets
     * and bare or quoted `key=value` / `key: value` secret pairs from diagnostic text.
     */
    public static function sanitizeText(#[\SensitiveParameter] string $text): string
    {
        $key = self::SECRET_KEY_PATTERN;
        $alreadyRedacted = '\[REDACTED\b|Bearer\s+\[REDACTED\b|Basic\s+\[REDACTED\b';

        $patterns = [
            '/\bBearer\s+(?!\[REDACTED\])[A-Za-z0-9._\-~+\/=]+/i' => 'Bearer [REDACTED]',
            '/\bBasic\s+(?!\[REDACTED\])[A-Za-z0-9+\/=]+/i' => 'Basic [REDACTED]',
            '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{4,}(?:\.[A-Za-z0-9_-]*)?/' => '[REDACTED_JWT]',
            // Escaped JSON quotes (`\"key\":\"secret...\"`), even when truncated before closing `\"`
            '/(?<![A-Za-z0-9_])(' . $key . ')(\\\\["\']\s*[:=]\s*\\\\")(?!' . $alreadyRedacted . ')((?:\\\\(?!")|[^"\\\\])+)(?=\\\\"|$)/i' => '$1$2[REDACTED]',
            '/(?<![A-Za-z0-9_])(' . $key . ')(\\\\["\']\s*[:=]\s*\\\\\')(?!' . $alreadyRedacted . ')((?:\\\\(?!\')|[^\'\\\\])+)(?=\\\\\'|$)/i' => '$1$2[REDACTED]',
            // Standard double-quoted or single-quoted values (including spaces and truncated payloads)
            '/(?<![A-Za-z0-9_])(' . $key . ')(["\']?\s*[:=]\s*")(?!' . $alreadyRedacted . ')((?:\\\\.|[^"\\\\]|\\\\$)+)(?="|$)/i' => '$1$2[REDACTED]',
            '/(?<![A-Za-z0-9_])(' . $key . ')(["\']?\s*[:=]\s*\')(?!' . $alreadyRedacted . ')((?:\\\\.|[^\'\\\\]|\\\\$)+)(?=\'|$)/i' => '$1$2[REDACTED]',
            // Unquoted `key=value` / `key: value`
            '/(?<![A-Za-z0-9_])(' . $key . ')(["\']?\s*[:=]\s*)(?!["\'\\\\])(?!' . $alreadyRedacted . ')([^&\s"\'<>},;\\\\]+)/i' => '$1$2[REDACTED]',
        ];

        $text = preg_replace(array_keys($patterns), array_values($patterns), $text) ?? '[REDACTED]';

        // Free text can contain a local account or an international phone number.
        // Skip ISO dates and digits embedded in references such as REF-12345678.
        return preg_replace_callback(
            '/(?<![a-z0-9])(?<![a-z0-9]-)(?!\d{4}-\d{2}-\d{2}\b)(?:(?:\+|00)\d(?:[ ().-]{0,3}\d){7,14}|(?:509[ ().-]{0,3})?\d(?:[ ().-]{0,3}\d){7})(?![a-z0-9])/i',
            static fn (array $match): string => self::maskPhone($match[0]),
            $text,
        ) ?? '[REDACTED]';
    }

    public static function maskPhone(#[\SensitiveParameter] string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        $len = strlen($digits);

        if ($len <= 4) {
            return '[REDACTED]';
        }

        $prefix = $len > 8 ? substr($digits, 0, 3) : substr($digits, 0, 2);
        $suffix = substr($digits, -2);

        return $prefix . str_repeat('*', max(2, $len - strlen($prefix) - 2)) . $suffix;
    }

    private static function isSensitiveKey(string $normalized): bool
    {
        if (in_array($normalized, self::SENSITIVE_KEYS, true)) {
            return true;
        }

        $compact = str_replace('_', '', $normalized);
        if (in_array($compact, self::COMPACT_SENSITIVE_KEYS, true)) {
            return true;
        }

        foreach (self::SENSITIVE_KEY_SUFFIXES as $suffix) {
            if (str_ends_with($normalized, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private static function normalizeKey(string $key): string
    {
        $normalized = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key) ?? $key;
        $normalized = preg_replace('/[\s\-]+/', '_', $normalized) ?? $normalized;

        return strtolower($normalized);
    }
}
