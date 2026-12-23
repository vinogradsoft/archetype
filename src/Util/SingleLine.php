<?php
declare(strict_types=1);

namespace Archetype\Util;

/** @internal Escape line breaks and NUL before counting bytes. Callers decide whether to trim. */
final class SingleLine
{
    public static function format(string $text, int $limit, bool $truncated = false): string
    {
        $text = str_replace(["\r", "\n", "\0"], ['\\r', '\\n', '\\0'], $text);
        $text = preg_replace('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? $text;
        return self::truncate($text, $limit, $truncated);
    }

    public static function truncate(string $text, int $limit, bool $truncated = false): string
    {
        if (strlen($text) <= $limit) {
            return $truncated ? $text . '...' : $text;
        }
        $prefix = substr($text, 0, $limit);
        // Check only the prefix on the common path. A hook may also have returned arbitrary bytes.
        if (preg_match('//u', $prefix) !== 1 && preg_match('//u', $text) === 1) {
            // A valid string with an invalid prefix was cut inside a character.
            $end = strlen($prefix);
            do {
                --$end;
            } while ((ord($prefix[$end]) & 0xc0) === 0x80);
            $prefix = substr($prefix, 0, $end);
        }
        return $prefix . '...';
    }
}
