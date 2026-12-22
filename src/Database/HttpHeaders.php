<?php
declare(strict_types=1);

namespace Archetype\Database;

/** @internal Check each input before projecting headers into a transport-specific format. */
final class HttpHeaders
{
    /** @return array<string, string> */
    public static function normalize(mixed $headers, string $context = 'HTTP'): array
    {
        if (!is_array($headers)) {
            throw new InvalidHttpInput("{$context} headers must be array when provided", 'headers must be array when provided');
        }
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[$name] = self::value($name, $value, $context);
        }
        return $normalized;
    }

    public static function value(string|int $name, mixed $value, string $context = 'HTTP'): string
    {
        if (!is_string($name)) {
            throw new InvalidHttpInput("{$context} header name must be string.", 'headers must use string header names');
        }
        if ($name === '') {
            throw new InvalidHttpInput("{$context} header name must not be empty.", 'headers must not contain empty header names');
        }
        if ($name !== trim($name)) {
            throw new InvalidHttpInput(
                "{$context} header name must not contain leading/trailing whitespace.",
                'headers names must not contain leading/trailing whitespace in production',
            );
        }
        if (preg_match('/^[!#$%&*+.^_`|~0-9A-Za-z-]+\z/', $name) !== 1) {
            $label = ExceptionMessageSanitizer::sanitizeOneLine($name);
            $short = ExceptionMessageSanitizer::policyLabel($name);
            throw new InvalidHttpInput(
                "{$context} header name '{$label}' contains invalid characters.",
                "headers contains invalid header name '{$short}'",
            );
        }
        if (is_scalar($value) || $value === null) {
            $value = (string)$value;
            if (preg_match('/[\r\n\x00]/', $value) !== 1) {
                return $value;
            }
            $reason = 'contains forbidden characters';
        } else {
            $reason = 'must be scalar';
        }
        $label = ExceptionMessageSanitizer::sanitizeOneLine($name);
        $short = ExceptionMessageSanitizer::policyLabel($name);
        throw new InvalidHttpInput("{$context} header '{$label}' value {$reason}.", "headers.{$short} {$reason}");
    }
}
