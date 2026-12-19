<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

/** @internal Shared lexical rules for generated SQL helpers and compile-time analysis. */
final class SqlLexer
{
    public const string AMBIGUOUS = "\0";
    public const string PROJECTION = '/*projection*/';
    public const string GROUP_BY = '/*groupBy*/';
    public const string IDENTIFIER_START = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_';
    public const string IDENTIFIER_CHARS = self::IDENTIFIER_START . '0123456789';

    /**
     * @param 'parameters'|'comments'|'tokens'|'columns'|'spans'|'dml' $mode
     * @param 'portable'|'standard'|'mysql' $dialect
     * @return \Generator<int, string> Byte offset => name, comment, top-level token or protected span.
     */
    public static function scan(string $sql, string $mode, string $dialect = 'portable'): \Generator
    {
        $len = strlen($sql);
        // Runtime helpers preserve unfinished fragments. DML analysis needs to distinguish a missing closer.
        $incomplete = $mode === 'dml' ? $len : $len - 1;
        $depth = 0;
        $skip = match ($mode) {
            'spans', 'comments' => "'\"`/$-#",
            'parameters' => "'\"`/$-#:",
            default => null,
        };
        for ($i = 0; $i < $len; $i++) {
            if ($skip !== null) {
                $i += strcspn($sql, $skip, $i);
                if ($i === $len) {
                    break;
                }
            }
            $ch = $sql[$i];

            // PostgreSQL uses # for XOR. MySQL parses --2 as arithmetic.
            $dashComment = $ch === '-' && ($sql[$i + 1] ?? '') === '-'
                && ($dialect === 'standard' || !isset($sql[$i + 2]) || ctype_space($sql[$i + 2]));
            if ($dashComment || ($ch === '#' && $dialect === 'mysql')) {
                $size = strcspn($sql, "\r\n", $i);
                if ($mode === 'comments' || $mode === 'spans') {
                    yield $i => substr($sql, $i, $size);
                }
                $i += $size - 1;
                continue;
            }

            $start = $i;
            if ($ch === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $incomplete : $end + 1;
            } elseif ($ch === '[' && ($mode === 'columns' || $mode === 'dml')) {
                $end = strpos($sql, ']', $i + 1);
                $i = $end === false ? $incomplete : $end;
            } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                // Backticks escape only by doubling. Other quotes also accept a backslash.
                $stops = $ch === '`' ? $ch : $ch . '\\';
                $i++;
                while ($i < $len) {
                    $i += strcspn($sql, $stops, $i);
                    if ($i === $len) {
                        break;
                    }
                    if ($sql[$i] === $ch && ($sql[$i + 1] ?? '') !== $ch) {
                        break;
                    }
                    if ($mode === 'dml' && $sql[$i] === '\\' && ($sql[$i + 1] ?? '') === $ch) {
                        // The connection's string escaping mode determines whether the quote closes.
                        $i = $len;
                        break;
                    }
                    $i += 2;
                }
            } elseif ($ch === '$' && ($delimiter = self::readDollarQuoteDelimiter($sql, $i)) !== null) {
                $size = strlen($delimiter);
                $end = strpos($sql, $delimiter, $i + $size);
                $i = $end === false ? $incomplete : $end + $size - 1;
            }
            if ($i !== $start) {
                if ($mode === 'spans') {
                    yield $start => substr($sql, $start, $i - $start + 1);
                } elseif ($mode === 'dml') {
                    if ($i >= $len) {
                        yield $start => self::AMBIGUOUS;
                        return;
                    }
                    if ($ch !== '/') {
                        // Preserve quoted identifiers. A literal occupies one operand.
                        yield $start => $ch === "'" || $ch === '$' ? '?' : substr($sql, $start, $i - $start + 1);
                    } elseif ($sql[$start + 2] === '!' || substr($sql, $start + 2, 2) === 'M!'
                        || str_contains(substr($sql, $start + 2, $i - $start - 3), '/*')) {
                        // Executable and nested comments have different meanings across providers.
                        yield $start => self::AMBIGUOUS;
                        return;
                    }
                } elseif ($mode === 'tokens' && $depth === 0 && $ch === '/') {
                    $marker = substr($sql, $start, $i - $start + 1);
                    if ($marker === self::PROJECTION || $marker === self::GROUP_BY) {
                        yield $start => $marker;
                    }
                } elseif ($mode === 'tokens' && $depth === 0 && ($ch === '"' || $ch === '`')) {
                    yield $start => '"'; // A quoted name occupies one token but never forms a keyword.
                } elseif ($mode === 'columns' && $ch !== '/' && $depth === 0) {
                    yield $start => strtoupper(substr($sql, $start + 1, $i - $start - 1));
                }
                continue;
            }

            if ($mode === 'tokens' || $mode === 'columns') {
                if ($ch === '(') {
                    if ($depth++ === 0) {
                        yield $i => '(';
                    }
                } elseif ($ch === ')') {
                    if ($depth > 0 && --$depth === 0) {
                        yield $i => ')';
                    }
                } elseif ($depth === 0 && $ch === ',' && $mode === 'tokens') {
                    yield $i => ',';
                } elseif ($depth === 0 && $ch === '|' && ($sql[$i + 1] ?? '') === '|') {
                    yield $i => '||';
                    $i++;
                } elseif ($depth === 0 && str_contains(self::IDENTIFIER_START, $ch)) {
                    $start = $i;
                    $i += strspn($sql, self::IDENTIFIER_CHARS, $i + 1);
                    if ($start === 0 || $sql[$start - 1] !== ':') {
                        yield $start => strtoupper(substr($sql, $start, $i - $start + 1));
                    }
                }
                continue;
            }
            if ($mode === 'dml') {
                if ($ch === '#' || $ch === '$' || ($ch === '-' && ($sql[$i + 1] ?? '') === '-')) {
                    yield $i => self::AMBIGUOUS;
                    return;
                }
                if (ctype_space($ch)) {
                    continue;
                }
                if (str_contains(self::IDENTIFIER_START, $ch)) {
                    $i += strspn($sql, self::IDENTIFIER_CHARS, $i + 1);
                    yield $start => strtoupper(substr($sql, $start, $i - $start + 1));
                } elseif ($ch === ':' && preg_match('/\G:[a-zA-Z_]\w*(?:\.[a-zA-Z_]\w*)*/', $sql, $match, 0, $i)) {
                    yield $start => $match[0];
                    $i += strlen($match[0]) - 1;
                } else {
                    yield $start => $ch;
                }
                continue;
            }
            if (
                $ch === ':'
                && $mode === 'parameters'
                && $i + 1 < $len
                && str_contains(self::IDENTIFIER_START, $sql[$i + 1])
                && ($i === 0 || $sql[$i - 1] !== ':')
            ) {
                $j = $i + 2 + strspn($sql, self::IDENTIFIER_CHARS, $i + 2);
                $name = substr($sql, $i + 1, $j - $i - 1);
                yield $i => $name;
                $i = $j - 1;
            }
        }
    }

    /** Normalize a single token from the portable DML subset, including a quoted identifier. */
    public static function identifier(string $token): ?string
    {
        if ($token === '') {
            return null;
        }
        $quote = $token[0];
        if ($quote === '"' || $quote === '`' || $quote === '[') {
            $token = strtoupper(substr($token, 1, -1));
        }
        return preg_match('/^[A-Z_][A-Z0-9_]*$/D', $token) ? $token : null;
    }

    private static function readDollarQuoteDelimiter(string $sql, int $offset): ?string
    {
        if (($sql[$offset] ?? '') !== '$') {
            return null;
        }

        $end = strpos($sql, '$', $offset + 1);
        if ($end === false) {
            return null;
        }

        $tag = substr($sql, $offset + 1, $end - ($offset + 1));
        if ($tag === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tag) === 1) {
            return substr($sql, $offset, ($end - $offset) + 1);
        }

        return null;
    }
}
