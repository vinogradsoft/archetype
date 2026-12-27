<?php
declare(strict_types=1);

namespace Archetype\Sql;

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
    public static function scan(
        string $sql,
        SqlScan $mode,
        string $dialect = 'portable',
        bool $rejectEscapedQuotes = false,
    ): \Generator {
        $len = strlen($sql);
        $rules = SqlLexicalRules::forMode($dialect);
        $fragments = $mode === SqlScan::Fragments || $mode === SqlScan::Statement;
        // Partial templates can still acquire a closer. A complete query must have its own.
        $raw = $mode === SqlScan::RawParameters;
        $complete = $fragments || $mode === SqlScan::Tokens || $mode === SqlScan::Dml || $raw;
        $incomplete = $complete ? $len : $len - 1;
        $depth = 0;
        $driverParameters = $mode === SqlScan::MapperParameters || $raw;
        // Portable input must catch SQLite's additional markers as well as
        // executable MySQL comments. Mapper templates are specialized later.
        $parameterDialect = $raw && $dialect === 'portable' ? 'sqlite' : $dialect;
        $subscripts = 0;
        $portableDml = $mode === SqlScan::Dml && $dialect === 'portable';
        $rejectEscapedQuotes = $rejectEscapedQuotes || $portableDml;
        $brackets = $rules->brackets || $portableDml || $mode === SqlScan::Columns;
        $continuedEscape = null;
        $skip = $mode->skipCharacters($brackets);
        for ($i = 0; $i < $len; $i++) {
            if ($skip !== null) {
                $i += strcspn($sql, $skip, $i);
                if ($i === $len) {
                    break;
                }
            } elseif ($sql[$i] === ' ') {
                continue;
            } elseif (str_contains(self::IDENTIFIER_START, $sql[$i]) || ord($sql[$i]) > 127
                || ($sql[$i] === '$' && $dialect === 'mysql' && ($sql[$i + 1] ?? '') !== '{')) {
                // Consume a whole word before checking punctuation. Only DML needs nested names.
                $start = $i;
                $i = self::wordEnd($sql, $i) - 1;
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

            // Clause and target checks can precede dialect specialization. A bound
            // value such as #{item.where} is one operand even in MySQL hash syntax.
            if (($ch === '#' || $ch === '$') && ($sql[$i + 1] ?? '') === '{'
                && ($mode === SqlScan::Tokens || ($ch === '#' && $mode === SqlScan::Dml)
                    || ($ch === '$' && $mode === SqlScan::TextParameters))
                && preg_match('/\G[#$]\{(' . self::PLACEHOLDER_NAME . ')\}/', $sql, $match, offset: $i) === 1) {
                if ($mode === SqlScan::TextParameters) {
                    yield $i => $match[1];
                } elseif ($depth === 0) {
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
                && (($sql[$i + 1] ?? '') !== '{' || !in_array($mode, [
                    SqlScan::Fragments, SqlScan::Spans, SqlScan::Comments, SqlScan::MapperParameters, SqlScan::TextParameters,
                ], true)))) {
                $end = $i + strcspn($sql, "\r\n", $i);
                if ($mode === SqlScan::Comments || $mode === SqlScan::Spans || $fragments) {
                    yield $i => substr($sql, $i, $end - $i);
                } elseif ($mode === SqlScan::PostgresPrepare && ($sql[$end] ?? '') === "\r"
                    && isset($sql[$end + 1]) && $sql[$end + 1] !== "\n") {
                    // PDO_PGSQL looks for LF to resume scanning after a line comment.
                    yield $end => "\r";
                }
                $i = $end - 1;
                continue;
            }

            $start = $i;
            if ($ch === '/' && ($sql[$i + 1] ?? '') === '*') {
                // A single opener cannot nest. Look for a second one at most once per scan.
                $nested ??= $rules->nestedComments && SqlLexicalRules::mayNest($sql);
                $end = $nested ? self::blockEnd($sql, $i + 2) : strpos($sql, '*/', $i + 2);
                $i = $end === false ? $incomplete : $end + 1;
                if ($mode === SqlScan::PostgresPrepare && $nested && $end !== false) {
                    $block = substr($sql, $start, $i - $start + 1);
                    if (strpos($block, '/*', 2) !== false) {
                        yield $start => $block;
                    }
                }
            } elseif ($ch === '[' && $brackets) {
                $end = strpos($sql, ']', $i + 1);
                $i = $end === false ? $incomplete : $end;
            } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                // Standard strings and quoted identifiers use doubling. PostgreSQL
                // escape strings and MySQL (unless NO_BACKSLASH_ESCAPES) also use \.
                $escape = $rules->backslashQuotes || $portableDml || $i === $continuedEscape
                    || ($rules->escapeStrings && $ch === "'" && $i > 0 && ($sql[$i - 1] === 'E' || $sql[$i - 1] === 'e')
                        && ($i === 1 || !self::continuesIdentifier($sql[$i - 2])));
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
                    if ($rejectEscapedQuotes && $sql[$i] === '\\' && ($sql[$i + 1] ?? '') === $ch) {
                        // Pairs of backslashes were consumed together. At an odd one before
                        // the matching delimiter the session determines whether the quote closes.
                        $i = $len;
                        break;
                    }
                    $i += 2;
                }
                if ($escape && $dialect === 'standard' && $i < $len) {
                    if ($mode === SqlScan::PostgresPrepare && $start === $continuedEscape) {
                        yield $start => substr($sql, $start, $i - $start + 1);
                    }
                    // Keep separate source spans so comment removal and byte offsets still work.
                    $continuedEscape = SqlLexicalRules::continuedQuote($sql, $i + 1);
                }
            } elseif ($parameterDialect === 'sqlite' && ($driverParameters || $mode === SqlScan::Tokens || $mode === SqlScan::Dml)
                && self::parameterPrefix($sql, $i, 'sqlite')) {
                // SQLite can bind even a complete PostgreSQL dollar-quoted word as one name.
                $name = self::sqliteName($ch, $sql, $i + 1);
                if ($name !== null) {
                    if ($driverParameters || $depth === 0) {
                        yield $i => $driverParameters ? $name : '?';
                    }
                    $i += strlen($name);
                }
                continue;
            } elseif ($ch === '$' && $driverParameters && ($parameterDialect === 'standard' || $parameterDialect === 'portable')
                && ctype_digit($sql[$i + 1] ?? '')) {
                // A digit cannot start a dollar tag. A native slot is neither a mapper path nor a PDO name.
                if (self::parameterPrefix($sql, $i, $parameterDialect)) {
                    $digits = strspn($sql, '0123456789', $i + 1);
                    yield $i => substr($sql, $i + 1, $digits);
                    $i += $digits;
                }
                continue;
            } elseif ($ch === '$' && $rules->dollarQuotes && ($delimiter = SqlLexicalRules::dollarDelimiter($sql, $i)) !== null) {
                if ($portableDml) {
                    yield $i => self::AMBIGUOUS;
                    return;
                }
                $size = strlen($delimiter);
                $end = strpos($sql, $delimiter, $i + $size);
                $i = $end === false ? $incomplete : $end + $size - 1;
            }
            if ($i !== $start) {
                if ($complete && $i >= $len) {
                    yield $start => self::ambiguousSpan($raw, $dialect, $start);
                    return;
                } elseif ($mode === SqlScan::Spans || $fragments) {
                    yield $start => substr($sql, $start, $i - $start + 1);
                } elseif ($mode === SqlScan::Dml) {
                    if ($ch !== '/') {
                        // Preserve quoted identifiers. A literal occupies one operand.
                        yield $start => $ch === "'" || $ch === '$' ? '?' : substr($sql, $start, $i - $start + 1);
                    } else {
                        $comment = substr($sql, $start, $i - $start + 1);
                        if ((($dialect === 'mysql' || $portableDml) && SqlLexicalRules::isExecutableComment($comment))
                            || ($portableDml && strpos($comment, '/*', 2) !== false)) {
                            yield $start => self::AMBIGUOUS;
                            return;
                        }
                    }
                } elseif (($mode === SqlScan::Tokens || $raw) && $ch === '/') {
                    $marker = substr($sql, $start, $i - $start + 1);
                    if (($dialect === 'mysql' || $dialect === 'portable') && SqlLexicalRules::isExecutableComment($marker)) {
                        yield $start => self::ambiguousSpan($raw, $dialect, $start);
                    } elseif ($mode === SqlScan::Tokens && $depth === 0 && ($marker === self::PROJECTION || $marker === self::GROUP_BY)) {
                        yield $start => $marker;
                    }
                } elseif ($mode === SqlScan::Tokens && $depth === 0) {
                    yield $start => $ch === "'" || $ch === '$' ? '?' : '"';
                } elseif ($mode === SqlScan::Columns && $ch !== '/' && $depth === 0) {
                    yield $start => strtoupper(substr($sql, $start + 1, $i - $start - 1));
                }
                continue;
            }

            if ($driverParameters) {
                $name = null;
                if ($ch === '?') {
                    // PDO doubles a literal question mark, including PostgreSQL's JSON operators.
                    // SQLite instead recognizes ? and ?NNN as positional slots.
                    if (($sql[$i + 1] ?? '') === '?') {
                        if ($parameterDialect === 'standard' || $parameterDialect === 'portable') {
                            ++$i;
                            continue;
                        }
                        if ($raw) {
                            throw new \RuntimeException('Adjacent parameters require a separator. Use the PostgreSQL dialect for ??');
                        }
                    }
                    $digits = strspn($sql, '0123456789', $i + 1);
                    $name = substr($sql, $i + 1, $digits);
                } elseif ($ch === '[') {
                    ++$subscripts;
                } elseif ($ch === ']' && $subscripts > 0) {
                    --$subscripts;
                } elseif ($ch === ':' && ($i === 0 || $sql[$i - 1] !== ':')) {
                    // PDO leaves a colon following an alphanumeric byte alone.
                    // This matters for PostgreSQL array slices such as a[1:upper].
                    if ($subscripts > 0 && $i > 0 && ctype_alnum($sql[$i - 1])) {
                        continue;
                    }
                    $name = ($sql[$i + 1] ?? '') === ':' && ($parameterDialect === 'sqlite' || $parameterDialect === 'portable')
                        ? self::sqliteColonName($sql, $i)
                        : self::driverName($sql, $i + 1, $parameterDialect);
                }
                if ($name !== null) {
                    $end = $i + strlen($name);
                    if ($raw && $parameterDialect === 'sqlite' && self::sqliteParameterSuffix($sql, $end + 1)) {
                        throw new \RuntimeException('Separate the parameter from its SQLite suffix or specify the SQL dialect');
                    }
                    yield $i => $name;
                    $i = $end;
                }
                continue;
            }

            if ($ch === ':' && ($mode === SqlScan::Parameters || $mode === SqlScan::Paths
                || $mode === SqlScan::Dml || $mode === SqlScan::Tokens)
                && $i + 1 < $len && str_contains(self::IDENTIFIER_START, $sql[$i + 1])
                && ($i === 0 || $sql[$i - 1] !== ':')
            ) {
                $j = self::parameterEnd($sql, $i + 1, $mode !== SqlScan::Parameters);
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
                if ($ch === '$' || ($portableDml && ($ch === '#' || ($ch === '-' && ($sql[$i + 1] ?? '') === '-')))) {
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

    /** A supplied query must resolve every marker. Other scans let the caller decide how to handle ambiguity. */
    private static function ambiguousSpan(bool $raw, string $dialect, int $offset): string
    {
        if ($raw) {
            throw new AmbiguousSqlException('locate parameters in', $dialect, $offset);
        }
        return self::AMBIGUOUS;
    }

    public static function hasExecutableComment(string $sql): bool
    {
        if (SqlLexicalRules::mayHaveExecutableComment($sql)) {
            foreach (self::scan($sql, SqlScan::Spans, 'mysql') as $span) {
                if (SqlLexicalRules::isExecutableComment($span)) {
                    return true;
                }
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

    /** Will replacing the span [start, end) with :name leave a separate path token? */
    public static function hasParameterBoundaries(string $sql, int $start, int $end): bool
    {
        if ($start > 0 && $sql[$start - 1] === ':') {
            return false;
        }
        if (!isset($sql[$end]) || ($sql[$end] === '$' && ($sql[$end + 1] ?? '') === '{')) {
            return true;
        }
        return !self::continuesParameter($sql, $end);
    }

    /**
     * A nested group can supply the digits before its left neighbour is known.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function dollarNumberAt(string $sql, int $at, string $dialect): ?string
    {
        return $dialect !== 'mysql' && ($sql[$at] ?? '') === '$' && ctype_digit($sql[$at + 1] ?? '')
            ? substr($sql, $at, 1 + strspn($sql, '0123456789', $at + 1)) : null;
    }

    /** SQLite accepts :name::part and :name(arg). A second colon may come from the next fragment. */
    public static function sqliteParameterSuffix(string $sql, int $offset): bool
    {
        return isset($sql[$offset]) && ($sql[$offset] === '('
            || ($sql[$offset] === ':' && (!isset($sql[$offset + 1]) || $sql[$offset + 1] === ':')));
    }

    /**
     * Given two non-overlapping SQL fragments, would their concatenation change
     * a parameter token or introduce a new one? The caller owns protected spans.
     * SqlFragments checks dollar numbers and SQLite colon runs on the outer join after applying all wrappers.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function parameterAtJoin(
        string $left,
        string $right,
        string $dialect = 'portable',
        bool $checkCombined = true,
    ): ?string {
        if ($left === '' || $right === '') {
            return null;
        }
        if ($checkCombined && ($dialect === 'standard' || $dialect === 'portable') && ctype_digit($right[0])
            && ($left[-1] === '$' || ctype_digit($left[-1]))) {
            // The join can be before the first digit or inside a slot number.
            $at = strrpos($left, '$');
            if ($at !== false && self::parameterPrefix($left, $at, $dialect)
                && $at + 1 + strspn($left, '0123456789', $at + 1) === strlen($left)
                && !self::endsInDashComment($left, $dialect)) {
                return substr($left, $at + 1) . substr($right, 0, strspn($right, '0123456789'));
            }
        }
        // A client without a declared dialect can execute the assembled SQL on SQLite.
        if ($dialect === 'portable') {
            $dialect = 'sqlite';
        }
        if ($left[-1] === ':') {
            if ($right[0] === ':') {
                if ($dialect === 'sqlite') {
                    $parameter = self::trailingParameter(substr($left, 0, -1));
                    if ($parameter !== null) {
                        return $parameter;
                    }
                }
                if (($right[1] ?? '') !== ':') {
                    // A compiled :name on the right must retain its own leading colon.
                    return self::driverName($right, 1, $dialect);
                }
            } elseif (!str_ends_with($left, '::')) {
                return self::driverName($right, 0, $dialect);
            }
            if (!$checkCombined || $dialect !== 'sqlite' || self::endsInDashComment($left, $dialect)) {
                return null;
            }
            // A trim can also remove the left side and expose a marker in the remainder.
            return self::sqliteColonName($right, 0, self::trailingColons($left))
                ?? self::sqliteColonName($right, 0);
        }
        if ($dialect === 'sqlite' && self::parameterPrefix($left, strlen($left) - 1, $dialect)) {
            if (!$checkCombined && $left[-1] === '$' && ctype_digit($right[0])) {
                return null;
            }
            return self::sqliteName($left[-1], $right, 0);
        }
        if (!self::continuesParameter($right, 0) && !($dialect === 'sqlite' && self::sqliteParameterSuffix($right, 0))) {
            return null;
        }
        if ($left[-1] === '.' && str_contains(self::IDENTIFIER_START, $right[0])) {
            return self::trailingParameter(substr($left, 0, -1));
        }
        return self::trailingParameter($left);
    }

    /**
     * Unlike a closed quote or block, a final line comment can end in a bare $ or digit.
     * @param 'portable'|'standard'|'sqlite' $dialect
     */
    private static function endsInDashComment(string $sql, string $dialect): bool
    {
        if (str_contains($sql, '--')) {
            foreach (self::scan($sql, SqlScan::Comments, $dialect) as $at => $comment) {
                if ($comment[0] === '-' && $at + strlen($comment) === strlen($sql)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The last token of a complete code fragment, without the leading colon. */
    public static function trailingParameter(string $left): ?string
    {
        $colon = strrpos($left, ':');
        if ($colon === false || !isset($left[$colon + 1]) || ($colon > 0 && $left[$colon - 1] === ':')
            || !str_contains(self::IDENTIFIER_START, $left[$colon + 1])) {
            return null;
        }
        $end = self::parameterEnd($left, $colon + 1, true);
        return $end === strlen($left) ? substr($left, $colon + 1) : null;
    }

    private static function parameterEnd(string $sql, int $start, bool $path): int
    {
        $end = $start + 1 + strspn($sql, self::IDENTIFIER_CHARS, $start + 1);
        return $path ? self::pathEnd($sql, $end) : $end;
    }

    /** PDO accepts digits at the start of a name. SQLite also accepts non-ASCII bytes. */
    private static function driverName(string $sql, int $start, string $dialect): ?string
    {
        if ($dialect === 'sqlite' && ($sql[$start] ?? '') === '$' && ($sql[$start + 1] ?? '') !== '{') {
            return self::sqliteName(':', $sql, $start);
        }
        if (!isset($sql[$start]) || (!str_contains(self::IDENTIFIER_CHARS, $sql[$start]) && ord($sql[$start]) < 128)) {
            return null;
        }
        $end = self::wordEnd($sql, $start);
        return substr($sql, $start, self::pathEnd($sql, $end) - $start);
    }

    /**
     * A dollar inside an identifier is neither a PostgreSQL slot nor a SQLite prefix.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function parameterPrefix(string $sql, int $offset, string $dialect): bool
    {
        return match ($sql[$offset]) {
            '@', '#' => $dialect === 'sqlite',
            '$' => $dialect !== 'mysql' && ($offset === 0 || !self::continuesIdentifier($sql[$offset - 1])),
            default => false,
        };
    }

    public static function trailingColons(string $sql): int
    {
        return strlen($sql) - strlen(rtrim($sql, ':'));
    }

    // SQLite allows pairs of colons before the first name byte, after the initial sigil.
    // Keep the pairs in the name. :n and :::n are different slots.
    private static function sqliteColonName(string $sql, int $start, int $preceding = 0): ?string
    {
        $count = strspn($sql, ':', $start);
        $at = $start + $count;
        $count += $preceding;
        if ($count < 3 || $count % 2 === 0 || !isset($sql[$at]) || !self::continuesIdentifier($sql[$at])
            || ($sql[$at] === '$' && ($sql[$at + 1] ?? '') === '{')) {
            return null;
        }
        return str_repeat(':', $count - 1) . self::sqliteName(':', $sql, $at);
    }

    /** A namespace or substitution can complete a SQLite name in another fragment. */
    private static function sqliteName(string $prefix, string $sql, int $start): ?string
    {
        // #{...} is a mapper input. SQLite does not bind a hash followed by a digit.
        if ($prefix === '#' && isset($sql[$start]) && ($sql[$start] === '{' || ctype_digit($sql[$start]))) {
            return null;
        }
        if (($sql[$start] ?? '') === '$'
            && preg_match('/\G\$\{' . self::PLACEHOLDER_NAME . '\}/', $sql, $match, offset: $start) === 1) {
            return $match[0];
        }
        $end = $start;
        // Keep even a partial :: after a sigil. The next piece may supply the rest.
        do {
            $end += strcspn($sql, self::WORD_END, $end);
            $colons = strspn($sql, ':', $end);
            $end += $colons;
        } while ($colons >= 2);
        if ($end === $start) {
            return null;
        }
        if (($sql[$end] ?? '') === '(' && preg_match('/\G\([^\s)]*\)/', $sql, $match, offset: $end) === 1) {
            $end += strlen($match[0]);
        }
        return substr($sql, $start, $end - $start);
    }

    private static function wordEnd(string $sql, int $start): int
    {
        $end = $start + 1 + strcspn($sql, self::WORD_END, $start + 1);
        // An adjacent text substitution belongs to the next token.
        return $sql[$end - 1] === '$' && ($sql[$end] ?? '') === '{' ? $end - 1 : $end;
    }

    private static function continuesParameter(string $sql, int $offset): bool
    {
        return self::continuesIdentifier($sql[$offset]) || self::pathEnd($sql, $offset) !== $offset;
    }

    public static function continuesIdentifier(string $byte): bool
    {
        return str_contains(self::IDENTIFIER_CHARS . '$', $byte) || ord($byte) > 127;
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
        return preg_match('/^[A-Z_][A-Z0-9_]*$/D', $token) === 1 ? $token : null;
    }
}
