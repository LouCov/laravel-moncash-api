<?php

namespace LouCov\LaravelMonCashApi\Support;

use Illuminate\Http\Client\Response;

/**
 * Builds a safe, loggable summary of a MonCash HTTP response.
 *
 * - JSON bodies are returned as an array with secrets redacted.
 * - Non-JSON bodies (e.g. an HTML error page from the gateway's servlet
 *   container) are reduced to a short, tag-free excerpt so diagnostics are
 *   not lost without leaking a full HTML page into logs.
 */
final class ResponseContext
{
    public const EXCERPT_LENGTH = 300;

    private const SENSITIVE_KEYS = [
        'access_token',
        'refresh_token',
        'id_token',
        'token',
        'client_secret',
        'secret',
        'secret_key',
        'password',
        'authorization',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function fromResponse(Response $response): array
    {
        $decoded = json_decode($response->body(), true);

        if (is_array($decoded)) {
            return self::redact($decoded);
        }

        return [
            'http_status'  => $response->status(),
            'content_type' => $response->header('Content-Type') ?: null,
            'body_excerpt' => self::excerpt($response->body()),
        ];
    }

    /**
     * @param  array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $data[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $data[$key] = self::redact($value);
            }
        }

        return $data;
    }

    public static function excerpt(string $body): string
    {
        // Drop <script>/<style> contents, then every remaining tag.
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $body) ?? $body;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text) > self::EXCERPT_LENGTH
            ? mb_substr($text, 0, self::EXCERPT_LENGTH) . '…'
            : $text;
    }
}
