<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Runtime\SqlLexer;

/** @internal Only infer assignments when every top-level left hand side is understood. */
final class StatementAnalyzer
{
    /** @return array<string,true>|null Uppercase, unqualified columns. Null means unknown. */
    public static function assignedColumns(string $sql): ?array
    {
        $depth = 0;
        $update = $set = $value = false;
        $columns = [];
        $name = null;
        foreach (SqlLexer::scan($sql, 'dml') as $token) {
            if ($token === '#' || $token === '$') {
                return null;
            }
            if ($token === '(') {
                if ($depth === 0 && $set && !$value) {
                    return null; // Row assignment.
                }
                $depth++;
                continue;
            }
            if ($token === ')') {
                if (--$depth < 0) {
                    return null;
                }
                continue;
            }
            if ($depth > 0) {
                continue;
            }
            if (!$set) {
                if ($token === 'UPDATE') {
                    $update = true;
                } elseif ($update && $token === 'SET') {
                    $set = true;
                }
                continue;
            }
            if ($value) {
                if ($token === 'WHERE' || $token === ';') {
                    break;
                }
                if ($token === ',') {
                    $name = null;
                    $value = false;
                }
                continue;
            }
            if ($name === null) {
                $name = self::identifier($token);
                if ($name === null) {
                    return null;
                }
            } elseif ($token === '.') {
                $name = null;
            } elseif ($token === '=') {
                $columns[$name] = true;
                $value = true;
            } else {
                return null;
            }
        }
        return $value && $depth === 0 ? $columns : null;
    }

    private static function identifier(string $token): ?string
    {
        $quote = $token[0];
        if ($quote === '"' || $quote === '`' || $quote === '[') {
            $token = strtoupper(substr($token, 1, -1));
        }
        return preg_match('/^[A-Z_][A-Z0-9_]*$/D', $token) ? $token : null;
    }
}
