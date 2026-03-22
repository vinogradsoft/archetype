<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

final class SqlTextProcessor
{
    public static function normalizeWhitespace(string $sql): string
    {
        $out = '';
        $len = strlen($sql);
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $lastWasSpace = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inSingle) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[$i + 1];
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $out .= "'";
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }

            if ($inDouble) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[$i + 1];
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $out .= '"';
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }

            if ($inBacktick) {
                $out .= $ch;
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $out .= '`';
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                $out .= $ch;
                $lastWasSpace = false;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $out .= $ch;
                $lastWasSpace = false;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                $out .= $ch;
                $lastWasSpace = false;
                continue;
            }

            if (ctype_space($ch)) {
                if (!$lastWasSpace) {
                    $out .= ' ';
                    $lastWasSpace = true;
                }
                continue;
            }

            $out .= $ch;
            $lastWasSpace = false;
        }

        return trim($out);
    }

    /**
     * @return string[]
     */
    public static function extractParams(string $sql): array
    {
        if (!preg_match_all('/#\\{([a-zA-Z_][a-zA-Z0-9_]*(?:\\.[a-zA-Z_][a-zA-Z0-9_]*)*)\\}/', $sql, $m)) {
            return [];
        }
        /** @var string[] $params */
        $params = $m[1];
        foreach ($params as $param) {
            self::validatePropertyPath($param, 'SQL placeholder');
        }
        return $params;
    }

    /**
     * @return string[]
     */
    public static function extractTextParams(string $sql): array
    {
        if (!preg_match_all('/\\$\\{([a-zA-Z_][a-zA-Z0-9_]*(?:\\.[a-zA-Z_][a-zA-Z0-9_]*)*)\\}/', $sql, $m)) {
            return [];
        }
        /** @var string[] $params */
        $params = $m[1];
        foreach ($params as $param) {
            self::validatePropertyPath($param, 'text placeholder');
        }
        return $params;
    }

    public static function convertPlaceholders(string $sql): string
    {
        return preg_replace('/#\\{([a-zA-Z_][a-zA-Z0-9_]*(?:\\.[a-zA-Z_][a-zA-Z0-9_]*)*)\\}/', ':$1', $sql) ?? $sql;
    }

    /**
     * @return array{0:string, 1:?string}
     */
    public static function validatePropertyPath(string $raw, string $context): array
    {
        $raw = trim($raw);
        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MapperParseException("Property path is too deep for {$context}: {$raw}");
        }
        foreach ($parts as $part) {
            if ($part === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $part)) {
                throw new MapperParseException("Invalid {$context} parameter '{$raw}'");
            }
        }
        return [$parts[0], $parts[1] ?? null];
    }
}
