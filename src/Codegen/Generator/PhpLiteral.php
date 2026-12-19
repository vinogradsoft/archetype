<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

/** @internal Literal PHP values used by mapper and aggregate class writers. */
final class PhpLiteral
{
    public static function renderSqlNowdoc(string $sql): string
    {
        // PHP also accepts indented labels and labels followed by punctuation.
        // Keep the delimiter out of the body without duplicating the PHP lexer.
        $label = 'SQL';
        if (str_contains($sql, $label)) {
            $label .= '_' . strtoupper(substr(sha1($sql), 0, 12));
            while (str_contains($sql, $label)) {
                $label .= '_';
            }
        }

        // A final CR would otherwise be swallowed together with the closing LF.
        $end = str_ends_with($sql, "\r") ? "\r\n" : "\n";
        return "<<<'{$label}'\n{$sql}{$end}{$label}";
    }

    /** @param string[] $values */
    public static function renderStringList(array $values): string
    {
        $items = array_map(static fn(string $value): string => var_export($value, true), $values);
        return '[' . implode(', ', $items) . ']';
    }

    /** @param array<array-key, mixed> $value */
    public static function renderArrayLiteral(array $value, int $indent): string
    {
        if ($value === []) {
            return '[]';
        }
        $pad = str_repeat(' ', $indent);
        $innerPad = str_repeat(' ', $indent + 4);
        $lines = ['['];
        foreach ($value as $key => $val) {
            $keyExpr = is_int($key) ? (string)$key : var_export((string)$key, true);
            if (is_array($val)) {
                $valExpr = self::renderArrayLiteral($val, $indent + 4);
            } else {
                $valExpr = var_export($val, true);
            }
            $lines[] = $innerPad . $keyExpr . ' => ' . $valExpr . ',';
        }
        $lines[] = $pad . ']';
        return implode("\n", $lines);
    }
}
