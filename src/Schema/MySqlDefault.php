<?php
declare(strict_types=1);

namespace Archetype\Schema;

/**
 * @internal In a resolved MySQL column only numbers and SQL expressions are strings.
 * Text always carries its own tag, including text that looks like SQL.
 * @phpstan-type Literal array{literal:string}
 */
final class MySqlDefault
{
    /** @phpstan-assert-if-true Literal $value */
    public static function isLiteral(mixed $value): bool
    {
        return is_array($value) && array_keys($value) === ['literal'] && is_string($value['literal']);
    }

    /** @return Literal|string */
    public static function fromSnapshot(mixed $value, string $type, bool $nullable, string $path): array|string
    {
        if (is_string($value) && strcasecmp($value, 'NULL') === 0) {
            if (!$nullable) {
                throw new \InvalidArgumentException("SQL NULL is invalid for a NOT NULL column at {$path}.");
            }
            return 'NULL';
        }
        $bit = self::bit($value, $type, $path);
        if ($bit !== null) {
            return $bit;
        }
        if (is_array($value)) {
            if (!self::isLiteral($value)) {
                throw new \InvalidArgumentException("Expected a single string literal at {$path}.");
            }
            return $value;
        }
        if (!is_scalar($value) || (is_float($value) && !is_finite($value))) {
            throw new \InvalidArgumentException("Invalid column default at {$path}.");
        }
        $text = match (true) {
            is_bool($value) => (string)(int)$value,
            is_float($value) => json_encode($value, JSON_THROW_ON_ERROR),
            default => (string)$value,
        };
        $number = self::number($text, $type);
        if ($number !== null) {
            return $number;
        }
        $time = self::timeExpression($text);
        if ($time !== null) {
            return $time;
        }
        // SQL-quoted defaults in mappings use doubled apostrophes. Backslash
        // escapes cannot be interpreted without knowing the session SQL mode.
        if (strlen($text) >= 2 && $text[0] === "'" && str_ends_with($text, "'")) {
            $body = substr($text, 1, -1);
            if (str_contains($body, '\\') || str_contains(str_replace("''", '', $body), "'")) {
                throw self::ambiguous($path);
            }
            return ['literal' => str_replace("''", "'", $body)];
        }
        if (str_contains($text, '(') && str_contains($text, ')')) {
            if (str_contains($text, '\\')) {
                throw self::ambiguous($path);
            }
            // Expression boundaries are checked by the DDL renderer.
            return $text;
        }
        return ['literal' => $text];
    }

    /**
     * MariaDB quotes literals in COLUMN_DEFAULT. MySQL returns the value itself
     * and marks expressions in EXTRA. Never classify unquoted MySQL text by its spelling.
     * @return Literal|string|null
     */
    public static function fromCatalog(
        ?string $value, string $type, string $extra, bool $mariaDb, string $column,
    ): array|string|null {
        if ($value === null || ($mariaDb && $value === 'NULL')) {
            return null;
        }
        $number = self::bit($value, $type, $column) ?? self::number($value, $type);
        if ($number !== null) {
            return $number;
        }
        $literal = $mariaDb
            ? str_starts_with($value, "'") && str_ends_with($value, "'")
            : !str_contains($extra, 'DEFAULT_GENERATED');
        if ($literal) {
            if (str_contains($value, '?')) {
                throw new \RuntimeException(
                    "Ambiguous MySQL DEFAULT at {$column}. The catalog can replace Unicode characters with '?'. "
                    . 'Use a snapshot with the original literal.'
                );
            }
            if ($mariaDb) {
                // MariaDB escapes the metadata even under NO_BACKSLASH_ESCAPES.
                $value = strtr(substr($value, 1, -1), [
                    "''" => "'", '\\\\' => '\\', '\0' => "\0", '\n' => "\n", '\r' => "\r",
                ]);
            }
            return ['literal' => $value];
        }
        $time = self::timeExpression($value);
        if ($time !== null) {
            return $time;
        }
        if (preg_match('/^convert\(0x([0-9a-f]+) using utf8mb4\)$/iD', $value, $m) === 1 && strlen($m[1]) % 2 === 0) {
            $bytes = hex2bin($m[1]);
            if ($bytes !== false && preg_match('//u', $bytes) === 1) {
                return ['literal' => $bytes];
            }
        }
        if (in_array(strtolower($value), ["convert(x'' using utf8mb4)", "convert(x\\'\\' using utf8mb4)"], true)) {
            return ['literal' => ''];
        }
        throw new \RuntimeException("Unsupported MySQL DEFAULT expression at {$column}.");
    }

    public static function literalSql(string $value, string $type): string
    {
        // Keep ordinary defaults usable by DEFAULT(column). TEXT needs an
        // expression on MySQL. A hex expression also survives utf8mb3 catalogs
        // where both supplementary characters and a real '?' read back as '?'.
        $hex = bin2hex($value);
        if (preg_match('/[?\xf0-\xf4]/', $value) === 1 || preg_match('/^(?:tiny|medium|long)?text\b/i', $type) === 1) {
            $bytes = $hex === '' ? "X''" : "0x{$hex}";
            return "(CONVERT({$bytes} USING utf8mb4))";
        }
        return "_utf8mb4 X'{$hex}'";
    }

    private static function ambiguous(string $path): \RuntimeException
    {
        return new \RuntimeException(
            "Unsafe column default at {$path}. Use a {\"literal\":\"...\"} value for text instead of SQL escapes."
        );
    }

    private static function timeExpression(string $value): ?string
    {
        if (preg_match('/^(?:CURRENT_TIMESTAMP|(?:CURRENT_TIMESTAMP|NOW)\(([0-9]*)\))$/iD', $value, $match) === 1) {
            $precision = $match[1] ?? '';
            if ($precision === '' || $precision === '0') {
                return 'CURRENT_TIMESTAMP';
            }
            if (strlen($precision) !== 1 || (int)$precision > 6) {
                throw new \RuntimeException('Unsupported MySQL DEFAULT timestamp precision. Expected 0 to 6.');
            }
            return "CURRENT_TIMESTAMP({$precision})";
        }
        return in_array(strtoupper($value), ['CURRENT_DATE', 'CURRENT_DATE()', 'CURDATE()', '(CURRENT_DATE)'], true)
            ? '(CURRENT_DATE)' : null;
    }

    /** Both catalogs expose BIT as b'...', including for decimal input. */
    private static function bit(mixed $value, string $type, string $path): ?string
    {
        if (preg_match('/^\s*bit\b(?:\s*\(\s*(\d+)\s*\))?/i', $type, $match) !== 1) {
            return null;
        }
        $width = (int)($match[1] ?? 1);
        $bits = null;
        if (is_string($value) && preg_match("/^b'([01]{1,64})'$/iD", $value, $digits) === 1) {
            $bits = ltrim($digits[1], '0');
        } elseif (is_bool($value) || is_int($value)) {
            if ((int)$value >= 0) {
                $bits = decbin((int)$value);
            }
        } elseif (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
            $decimal = ltrim($value, '0');
            if ($decimal === '' || (string)(int)$decimal === $decimal) {
                $bits = decbin((int)$decimal);
            }
        }
        if ($bits === null || $width < 1 || $width > 64 || strlen($bits) > $width) {
            throw new \RuntimeException("Invalid BIT default at {$path}. Use b'...' matching the column width.");
        }
        return $bits === '' ? "b'0'" : "b'{$bits}'";
    }

    /** Decimal values stay exact, even above PHP_INT_MAX. */
    private static function number(string $value, string $type): ?string
    {
        if (!is_numeric($value) || preg_match('/^\s*(?:tinyint|smallint|mediumint|int(?:eger)?|bigint|decimal|dec|numeric|fixed|float|double|real|bool(?:ean)?|year)\b/i', $type) !== 1) {
            return null;
        }
        $value = trim($value);
        $parts = explode('e', strtolower(ltrim($value, '+-')), 2);
        $exponent = (int)($parts[1] ?? 0);
        // Bound expansion before padding. This range also covers finite binary64 values.
        if ($exponent < -324 || $exponent > 308) {
            throw new \RuntimeException('Unsupported MySQL DEFAULT exponent. Expected -324 to 308.');
        }
        [$whole, $fraction] = explode('.', $parts[0], 2) + [1 => ''];
        if ($exponent !== 0) {
            $digits = $whole . $fraction;
            $point = strlen($whole) + $exponent;
            $whole = $point > 0 ? str_pad(substr($digits, 0, $point), $point, '0') : '';
            $fraction = str_repeat('0', max(0, -$point)) . substr($digits, max(0, $point));
        }
        $whole = ltrim($whole, '0');
        $fraction = rtrim($fraction, '0');
        if ($whole === '' && $fraction === '') {
            return '0';
        }
        return ($value[0] === '-' ? '-' : '') . ($whole === '' ? '0' : $whole)
            . ($fraction === '' ? '' : '.' . $fraction);
    }
}
