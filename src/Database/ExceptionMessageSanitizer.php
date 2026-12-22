<?php
declare(strict_types=1);

namespace Archetype\Database;

use Archetype\Util\SingleLine;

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
        return SingleLine::format($value, $maxLen);
    }

    public static function policyLabel(string $value): string
    {
        return SingleLine::format($value, 128);
    }

    /**
     * Sanitize (single-line), redact common secrets and truncate.
     */
    public static function sanitizeAndRedactSecrets(string $value, int $maxLen = 512): string
    {
        return self::sanitizeOneLine(self::redactSecrets($value), $maxLen);
    }

    public static function requestError(string $message, string $uri): string
    {
        return self::requestDetail($message, $uri, self::redactUriForExceptionMessage($uri));
    }

    public static function transportError(string $message, string $uri): string
    {
        $safeUri = self::redactUriForExceptionMessage($uri);
        return "HTTP request failed ({$safeUri}): " . self::requestDetail($message, $uri, $safeUri);
    }

    private static function requestDetail(string $message, string $uri, string $safeUri): string
    {
        // Redacting a token or truncating first can prevent a match and leave userinfo in the message.
        return self::sanitizeAndRedactSecrets(str_replace($uri, $safeUri, $message));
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
            $scheme = strtolower($parts['scheme'] ?? '');
            $host = strtolower($parts['host'] ?? '');
            $port = $parts['port'] ?? null;
            $path = $parts['path'] ?? '';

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
        $base = preg_split('/[?#]/', $uri, 2)[0] ?? $uri;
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
}
