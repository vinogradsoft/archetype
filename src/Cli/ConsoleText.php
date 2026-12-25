<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Util\SingleLine;

/** @internal Escape terminal controls in report data. Only SQL can continue on another line. */
final class ConsoleText
{
    public static function line(string $text): string
    {
        return self::escape($text, null);
    }

    public static function message(string $text): string
    {
        return SingleLine::truncate(self::line(trim($text)), 4096);
    }

    public static function sql(string $sql, string $continuationIndent): string
    {
        return self::escape(str_replace("\r\n", "\n", $sql), $continuationIndent);
    }

    private static function escape(string $text, ?string $indent): string
    {
        // C0, DEL, C1, Unicode line separators and bidirectional formatting controls.
        return preg_replace_callback(
            '/[\p{Cc}\x{061c}\x{200e}\x{200f}\x{2028}-\x{202e}\x{2066}-\x{2069}]/u',
            static fn(array $match): string => match ($match[0]) {
                "\0" => '\0',
                "\r" => '\r',
                "\n" => $indent === null ? '\n' : "\n" . $indent,
                "\t" => '\t',
                default => self::hexEscape($match[0]),
            },
            $text,
        ) ?? addcslashes($text, "\000..\037\177..\377"); // A local filename need not be valid UTF-8.
    }

    private static function hexEscape(string $control): string
    {
        if (strlen($control) === 1) {
            return sprintf('\x%02X', ord($control));
        }
        return substr(json_encode($control, JSON_THROW_ON_ERROR), 1, -1);
    }
}
