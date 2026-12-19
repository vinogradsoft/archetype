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
    /** Candidate name. The parser also validates each path component and the path depth. */
    public const string PLACEHOLDER_NAME = '[a-zA-Z_][a-zA-Z0-9_.]*';

    /**
     * @param 'parameters'|'paths'|'comments'|'tokens'|'columns'|'spans'|'fragments'|'dml' $mode
     * @param 'portable'|'standard'|'mysql' $dialect
     * @return \Generator<int, string> Byte offset => name, comment, top-level token or protected span.
     */
    public static function scan(string $sql, string $mode, string $dialect = 'portable'): \Generator
    {
        $len = strlen($sql);
        // Runtime helpers preserve unfinished fragments. Compiler checks need to detect a missing closer.
        $incomplete = $mode === 'dml' || $mode === 'fragments' ? $len : $len - 1;
        $depth = 0;
        $skip = match ($mode) {
            'spans', 'comments', 'fragments' => "'\"`/$-#",
            'parameters', 'paths' => "'\"`/$-#:",
            default => null,
        };
        for ($i = 0; $i < $len; $i++) {
            if ($skip !== null) {
                $i += strcspn($sql, $skip, $i);
                if ($i === $len) {
                    break;
                }
            } elseif ($sql[$i] === ' ') {
                continue;
            } elseif (str_contains(self::IDENTIFIER_START, $sql[$i])) {
                // Consume a whole word before checking punctuation. Only DML needs nested names.
                $start = $i;
                $i += strspn($sql, self::IDENTIFIER_CHARS, $i + 1);
                if ($mode === 'dml' || ($depth === 0 && ($start === 0 || $sql[$start - 1] !== ':'))) {
                    yield $start => strtoupper(substr($sql, $start, $i - $start + 1));
                } elseif ($mode === 'tokens' && $depth === 0 && ($start === 1 || $sql[$start - 2] !== ':')) {
                    // Before binding, the property of :scope.union is not a SQL keyword.
                    $i = self::pathEnd($sql, $i + 1) - 1;
                }
                continue;
            }
            $ch = $sql[$i];

            // Clause validation can run before the dialect-specific replacement of
            // #{user.id}. Neither the marker nor a member named "union" is SQL.
            if (($ch === '#' || $ch === '$') && ($sql[$i + 1] ?? '') === '{' && $mode === 'tokens'
                && preg_match('/\G[#$]\{' . self::PLACEHOLDER_NAME . '\}/', $sql, $match, offset: $i) === 1) {
                $i += strlen($match[0]) - 1;
                continue;
            }

            // PostgreSQL uses # for XOR. MySQL parses --2 as arithmetic.
            $dashComment = $ch === '-' && ($sql[$i + 1] ?? '') === '-'
                && ($dialect === 'standard' || !isset($sql[$i + 2]) || ctype_space($sql[$i + 2]));
            // While reading mapper spans a raw #{name} starts a parameter, never a comment.
            if ($dashComment || ($ch === '#' && $dialect === 'mysql'
                && (($sql[$i + 1] ?? '') !== '{' || !in_array($mode, ['fragments', 'spans', 'comments'], true)))) {
                $size = strcspn($sql, "\r\n", $i);
                if ($mode === 'comments' || $mode === 'spans' || $mode === 'fragments') {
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
                // Standard strings and quoted identifiers use doubling. PostgreSQL
                // escape strings and MySQL (unless NO_BACKSLASH_ESCAPES) also use \.
                $escape = $dialect === 'mysql' || $mode === 'dml'
                    || ($ch === "'" && $i > 0 && ($sql[$i - 1] === 'E' || $sql[$i - 1] === 'e')
                        && ($i === 1 || !str_contains(self::IDENTIFIER_CHARS . '$', $sql[$i - 2])));
                $stops = $escape && $ch !== '`' ? $ch . '\\' : $ch;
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
                if ($mode === 'fragments' && $i >= $len) {
                    yield $start => self::AMBIGUOUS;
                } elseif ($mode === 'spans' || $mode === 'fragments') {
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
            }
            if (
                $ch === ':'
                && ($mode === 'parameters' || $mode === 'paths' || $mode === 'dml')
                && $i + 1 < $len
                && str_contains(self::IDENTIFIER_START, $sql[$i + 1])
                && ($i === 0 || $sql[$i - 1] !== ':')
            ) {
                $j = $i + 2 + strspn($sql, self::IDENTIFIER_CHARS, $i + 2);
                if ($mode !== 'parameters') {
                    $j = self::pathEnd($sql, $j);
                }
                $nameStart = $mode === 'dml' ? $i : $i + 1;
                yield $i => substr($sql, $nameStart, $j - $nameStart);
                $i = $j - 1;
            } elseif ($mode === 'dml') {
                yield $start => $ch;
            }
        }
    }

    public static function hasBackslashQuotes(string $sql): bool
    {
        return str_contains($sql, "\\'") || str_contains($sql, '\\"');
    }

    /** End of a mapper placeholder before assignment of a PDO-compatible name. */
    private static function pathEnd(string $sql, int $end): int
    {
        if (($sql[$end] ?? '') === '.' && isset($sql[$end + 1]) && str_contains(self::IDENTIFIER_START, $sql[$end + 1])) {
            return $end + 1 + strspn($sql, self::IDENTIFIER_CHARS, $end + 1);
        }
        return $end;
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
        // A dollar tag attached to a PostgreSQL identifier is part of its name.
        if ($offset > 0 && (str_contains(self::IDENTIFIER_CHARS . '$', $sql[$offset - 1]) || ord($sql[$offset - 1]) > 127)) {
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
