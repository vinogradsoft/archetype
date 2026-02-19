<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

final class LogLevel
{
    public const DEBUG = 100;
    public const INFO = 200;
    public const WARN = 300;
    public const ERROR = 400;

    public static function normalize(int|string $level): int
    {
        if (is_int($level)) {
            return $level;
        }
        $name = strtolower(trim($level));
        return match ($name) {
            'debug' => self::DEBUG,
            'info' => self::INFO,
            'warn', 'warning' => self::WARN,
            'error' => self::ERROR,
            default => self::DEBUG,
        };
    }

    public static function name(int $level): string
    {
        return match (true) {
            $level >= self::ERROR => 'error',
            $level >= self::WARN => 'warn',
            $level >= self::INFO => 'info',
            default => 'debug',
        };
    }

    public static function allows(int $level, int $minLevel): bool
    {
        return $level >= $minLevel;
    }
}
