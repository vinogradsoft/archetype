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
    // SQL names, unlike mapper paths, allow embedded $ and non-ASCII bytes.
    // Stop at whitespace or ASCII punctuation other than _ and $.
    private const string WORD_END = " \t\n\r\v\f\0!\"#%&'()*+,-./:;<=>?@[\\]^`{|}~";
    /** Candidate name. The parser also validates each path component and the path depth. */
    public const string PLACEHOLDER_NAME = '[a-zA-Z_][a-zA-Z0-9_.]*';

    /**
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     * @return \Generator<int, string> Byte offset => name, comment, top-level token or protected span.
     */
    public static function scan(string $sql, SqlScan $mode, string $dialect = 'portable'): \Generator
    {
        $len = strlen($sql);
        $rules = SqlLexicalRules::forMode($dialect);
        $fragments = $mode === SqlScan::Fragments || $mode === SqlScan::Statement;
        // Runtime helpers preserve unfinished fragments. Compiler checks need to detect a missing closer.
        $incomplete = $mode === SqlScan::Dml || $fragments || $mode === SqlScan::Tokens ? $len : $len - 1;
        $depth = 0;
        $brackets = $rules->brackets || $mode === SqlScan::Dml || $mode === SqlScan::Columns;
        $skip = $mode->skipCharacters($brackets);
        for ($i = 0; $i < $len; $i++) {
            if ($skip !== null) {
                $i += strcspn($sql, $skip, $i);
                if ($i === $len) {
                    break;
                }
            } elseif ($sql[$i] === ' ') {
                continue;
            } elseif (str_contains(self::IDENTIFIER_START, $sql[$i]) || ord($sql[$i]) > 127) {
                // Consume a whole word before checking punctuation. Only DML needs nested names.
                $start = $i;
                $i += strcspn($sql, self::WORD_END, $i + 1);
                if ($sql[$i] === '$' && ($sql[$i + 1] ?? '') === '{') {
                    --$i; // Adjacent text substitution belongs to the next token.
                }
                if ($mode === SqlScan::Dml || $depth === 0) {
                    yield $start => strtoupper(substr($sql, $start, $i - $start + 1));
                }
                continue;
            } elseif ($mode === SqlScan::Tokens && str_contains('=.,*<>+', $sql[$i])) {
                if ($depth === 0) {
                    yield $i => $sql[$i];
                }
                continue;
            }
            $ch = $sql[$i];

            // Clause validation can run before the dialect-specific replacement of
            // #{user.id}. Neither the marker nor a member named "union" is SQL.
            if (($ch === '#' || $ch === '$') && ($sql[$i + 1] ?? '') === '{' && $mode === SqlScan::Tokens
                && preg_match('/\G[#$]\{' . self::PLACEHOLDER_NAME . '\}/', $sql, $match, offset: $i) === 1) {
                if ($depth === 0) {
                    yield $i => '?';
                }
                $i += strlen($match[0]) - 1;
                continue;
            }

            // PostgreSQL uses # for XOR. MySQL parses --2 as arithmetic.
            $dashComment = $ch === '-' && ($sql[$i + 1] ?? '') === '-'
                && ($rules->dashWithoutSpace || !isset($sql[$i + 2]) || ctype_space($sql[$i + 2]));
            // While reading mapper spans a raw #{name} starts a parameter, never a comment.
            if ($dashComment || ($ch === '#' && $rules->hashComments
                && (($sql[$i + 1] ?? '') !== '{' || !in_array($mode, [SqlScan::Fragments, SqlScan::Spans, SqlScan::Comments], true)))) {
                $size = strcspn($sql, "\r\n", $i);
                if ($mode === SqlScan::Comments || $mode === SqlScan::Spans || $fragments) {
                    yield $i => substr($sql, $i, $size);
                }
                $i += $size - 1;
                continue;
            }

            $start = $i;
            if ($ch === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = $rules->nestedComments ? self::blockEnd($sql, $i + 2) : strpos($sql, '*/', $i + 2);
                $i = $end === false ? $incomplete : $end + 1;
            } elseif ($ch === '[' && $brackets) {
                $end = strpos($sql, ']', $i + 1);
                $i = $end === false ? $incomplete : $end;
            } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                // Standard strings and quoted identifiers use doubling. PostgreSQL
                // escape strings and MySQL (unless NO_BACKSLASH_ESCAPES) also use \.
                $escape = $rules->backslashQuotes || $mode === SqlScan::Dml
                    || ($rules->escapeStrings && $ch === "'" && $i > 0 && ($sql[$i - 1] === 'E' || $sql[$i - 1] === 'e')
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
                    if ($mode === SqlScan::Dml && $sql[$i] === '\\' && ($sql[$i + 1] ?? '') === $ch) {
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
                if (($fragments || $mode === SqlScan::Tokens) && $i >= $len) {
                    yield $start => self::AMBIGUOUS;
                    return;
                } elseif ($mode === SqlScan::Spans || $fragments) {
                    yield $start => substr($sql, $start, $i - $start + 1);
                } elseif ($mode === SqlScan::Dml) {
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
                } elseif ($mode === SqlScan::Tokens && $ch === '/') {
                    $marker = substr($sql, $start, $i - $start + 1);
                    if (($dialect === 'mysql' || $dialect === 'portable') && self::isExecutableComment($marker)) {
                        yield $start => self::AMBIGUOUS;
                    } elseif ($depth === 0 && ($marker === self::PROJECTION || $marker === self::GROUP_BY)) {
                        yield $start => $marker;
                    }
                } elseif ($mode === SqlScan::Tokens && $depth === 0) {
                    yield $start => $ch === "'" || $ch === '$' ? '?' : '"';
                } elseif ($mode === SqlScan::Columns && $ch !== '/' && $depth === 0) {
                    yield $start => strtoupper(substr($sql, $start + 1, $i - $start - 1));
                }
                continue;
            }

            if ($ch === ':' && ($mode === SqlScan::Parameters || $mode === SqlScan::Paths
                || $mode === SqlScan::Dml || $mode === SqlScan::Tokens)
                && $i + 1 < $len && str_contains(self::IDENTIFIER_START, $sql[$i + 1])
                && ($i === 0 || $sql[$i - 1] !== ':')
            ) {
                $j = $i + 2 + strspn($sql, self::IDENTIFIER_CHARS, $i + 2);
                if ($mode !== SqlScan::Parameters) {
                    $j = self::pathEnd($sql, $j);
                }
                if ($mode === SqlScan::Tokens) {
                    if ($depth === 0) {
                        yield $i => '?';
                    }
                } else {
                    $nameStart = $mode === SqlScan::Dml ? $i : $i + 1;
                    yield $i => substr($sql, $nameStart, $j - $nameStart);
                }
                $i = $j - 1;
                continue;
            }
            if ($mode === SqlScan::Tokens || $mode === SqlScan::Columns) {
                if ($ch === '(') {
                    if ($depth++ === 0) {
                        // Only parentheses and protected spans affect the outer
                        // boundary. Skip entire runs of inner expressions and binds.
                        $skip = SqlScan::nestedCharacters($brackets);
                        yield $i => '(';
                    }
                } elseif ($ch === ')') {
                    if ($depth === 0 && $mode === SqlScan::Tokens) {
                        yield $i => self::AMBIGUOUS;
                    } elseif ($depth > 0 && --$depth === 0) {
                        $skip = null;
                        yield $i => ')';
                    }
                } elseif ($depth === 0 && $ch === '|' && ($sql[$i + 1] ?? '') === '|') {
                    yield $i => '||';
                    $i++;
                } elseif ($depth === 0 && $mode === SqlScan::Tokens && !ctype_space($ch)) {
                    if (ctype_digit($ch)) {
                        yield $i => '?';
                        $i += strspn($sql, '0123456789.', $i + 1);
                    } else {
                        yield $i => $ch;
                    }
                }
                continue;
            }
            if ($mode === SqlScan::Dml) {
                if ($ch === '#' || $ch === '$' || ($ch === '-' && ($sql[$i + 1] ?? '') === '-')) {
                    yield $i => self::AMBIGUOUS;
                    return;
                }
                if (ctype_space($ch)) {
                    continue;
                }
                yield $start => $ch;
            }
        }
        if ($mode === SqlScan::Tokens && $depth !== 0) {
            yield $len => self::AMBIGUOUS;
        }
    }

    public static function isExecutableComment(string $span): bool
    {
        return str_starts_with($span, '/*!') || str_starts_with($span, '/*M!');
    }

    /** Byte position of the outer closing star. Delimiters cannot overlap. */
    private static function blockEnd(string $sql, int $at): int|false
    {
        $depth = 1;
        $length = strlen($sql);
        while ($at < $length) {
            $at += strcspn($sql, '/*', $at);
            if ($at + 1 >= $length) {
                break;
            }
            if ($sql[$at] === '/' && $sql[$at + 1] === '*') {
                ++$depth;
                $at += 2;
            } elseif ($sql[$at] === '*' && $sql[$at + 1] === '/') {
                if (--$depth === 0) {
                    return $at;
                }
                $at += 2;
            } else {
                ++$at;
            }
        }
        return false;
    }

    /** Includes only actual blocks, ignoring delimiters in strings and line comments. */
    public static function nestedCommentOffset(string $sql): ?int
    {
        if (SqlLexicalRules::mayNest($sql)) {
            foreach (self::scan($sql, SqlScan::Spans, 'standard') as $start => $span) {
                if ($span[0] === '/' && strpos($span, '/*', 2) !== false) {
                    return $start;
                }
            }
        }
        return null;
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
