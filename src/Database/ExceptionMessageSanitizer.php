<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 * Helpers to keep exception messages safe for logs:
 * - single-line (no CR/LF/NUL, no control chars)
 * - best-effort redaction of common secrets (tokens/passwords)
 *
 * This is intentionally conservative and internal.
 */
final class ExceptionMessageSanitizer
{
    private function __construct() {}

    public static function sanitizeOneLine(string $value, int $maxLen = 256): string
    {
        $value = self::normalizeSingleLine($value);
        if (strlen($value) > $maxLen) {
            return substr($value, 0, $maxLen) . '...';
        }
        return $value;
    }

    /**
     * Sanitize (single-line), redact common secrets and truncate.
     */
    public static function sanitizeAndRedactSecrets(string $value, int $maxLen = 512): string
    {
        $value = self::redactSecrets($value);
        $value = self::normalizeSingleLine($value);
        if (strlen($value) > $maxLen) {
            return substr($value, 0, $maxLen) . '...';
        }
        return $value;
    }

    /**
     * Redact URIs for exception messages to avoid leaking secrets via query/userinfo.
     */
    public static function redactUriForExceptionMessage(string $uri): string
    {
        $uri = trim($uri);
        if ($uri === '') {
            return '<empty>';
        }

        $parts = parse_url($uri);
        if (is_array($parts)) {
            $scheme = strtolower((string)($parts['scheme'] ?? ''));
            $host = strtolower((string)($parts['host'] ?? ''));
            $port = $parts['port'] ?? null;
            $path = (string)($parts['path'] ?? '');

            $safe = '';
            if ($scheme !== '') {
                $safe .= $scheme . '://';
            }
            if ($host !== '') {
                $safe .= $host;
            }
            if (is_int($port) && $port > 0) {
                $safe .= ':' . $port;
            }
            if ($path !== '') {
                $safe .= $path;
            }
            if ($safe !== '') {
                return self::sanitizeOneLine($safe);
            }
        }

        // Fallback: strip query/fragment and redact userinfo for best-effort safety.
        $base = (string)(preg_split('/[?#]/', $uri, 2)[0] ?? $uri);
        $base = preg_replace('#//[^/]*@#', '//<redacted>@', $base) ?? $base;
        return self::sanitizeOneLine($base);
    }

    public static function redactSecrets(string $value): string
    {
        $secretKeyPattern = '(?:client_secret|clientSecret|client-secret|access_token|accessToken|access-token|refresh_token|refreshToken|refresh-token|id_token|idToken|id-token|password|passwd|api_key|apiKey|api-key|apikey|token|secret)';

        $replacements = [
            // Authorization header values.
            '/(\\bAuthorization\\s*:\\s*Bearer\\s+)[^\\s]+/i' => '$1<redacted>',
            '/(\\bAuthorization\\s*:\\s*Basic\\s+)[^\\s]+/i' => '$1<redacted>',

            // Common "Bearer <token>" / "Basic <token>" fragments.
            '/(\\bBearer\\s+)[^\\s]+/i' => '$1<redacted>',
            '/(\\bBasic\\s+)[^\\s]+/i' => '$1<redacted>',

            // querystring-like / key=value secrets.
            '/\\b(' . $secretKeyPattern . ')\\s*=\\s*([^\\s&]+)/i' => '$1=<redacted>',

            // JSON-ish secrets: "key":"value" or 'key':'value'.
            '/(\"' . $secretKeyPattern . '\"\\s*:\\s*\")[^\"]*(\")/i' => '$1<redacted>$2',
            "/('" . $secretKeyPattern . "'\\s*:\\s*')[^']*(')/i" => '$1<redacted>$2',

            // PHP array-ish secrets: 'key' => 'value' or "key" => "value".
            "/('" . $secretKeyPattern . "'\\s*=>\\s*')[^']*(')/i" => '$1<redacted>$2',
            '/(\"' . $secretKeyPattern . '\"\\s*=>\\s*\")[^\"]*(\")/i' => '$1<redacted>$2',
        ];

        foreach ($replacements as $pattern => $replacement) {
            $value = preg_replace($pattern, $replacement, $value) ?? $value;
        }
        return $value;
    }

    private static function normalizeSingleLine(string $value): string
    {
        // Keep messages single-line to avoid log injection.
        $value = str_replace(["\r", "\n", "\0"], ['\\r', '\\n', '\\0'], $value);
        return preg_replace('/[\\x01-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/', '', $value) ?? $value;
    }
}
