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

    /**
     * Sanitize (single-line), redact common secrets and truncate.
     */
    public static function sanitizeAndRedactSecrets(string $value, int $maxLen = 512): string
    {
        return self::sanitizeOneLine(self::redactSecrets($value), $maxLen);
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
