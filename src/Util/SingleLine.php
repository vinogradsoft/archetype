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
        return $truncated || strlen($text) > $limit ? substr($text, 0, $limit) . '...' : $text;
    }
}
