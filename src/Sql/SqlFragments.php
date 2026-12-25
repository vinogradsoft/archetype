<?php
declare(strict_types=1);

namespace Archetype\Sql;

final class SqlFragments
{
    /**
     * Check bindings at their actual joins, including those exposed by empty substitutions.
     * A nested result can still lose a trim prefix or acquire the start of an identifier.
     * @internal
     * @param list<string> $parts
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function join(
        array $parts,
        string $separator = '',
        string $open = '',
        string $close = '',
        string $dialect = 'portable',
        bool $identifiers = false,
        bool $nested = false,
    ): string {
        $sql = $open . implode($separator, $parts) . $close;
        if (!$nested && $dialect !== 'mysql'
            && (($dialect !== 'standard' && SqlLexicalRules::mayHaveSqliteColonName($sql))
                || (str_contains($sql, '$') && SqlLexicalRules::mayHaveDollarNumber($sql)))) {
            // The run can span any number of fragments. Inspect it in its final lexical context.
            foreach (SqlLexer::scan($sql, SqlScan::MapperParameters, $dialect) as $at => $name) {
                if (($sql[$at] === '$' && ctype_digit($name[0])) || ($sql[$at] === ':' && $name[0] === ':')) {
                    throw new \RuntimeException('Text substitution creates a SQL parameter. Separate the parameter from adjacent text');
                }
            }
        }
        $offset = strlen($open);
        $checked = 0;
        $previous = $open;
        foreach ($parts as $index => $part) {
            if ($index !== 0 && $separator !== '') {
                $previous = self::checkJoin($previous, $separator, $dialect);
                if ($identifiers && $offset > $checked) {
                    $checked = SqlIdentifiers::joinedNameEnd($sql, $offset);
                }
                $offset += strlen($separator);
            }
            if ($part !== '') {
                $previous = self::checkJoin($previous, $part, $dialect);
                if ($identifiers && $offset > $checked) {
                    $checked = SqlIdentifiers::joinedNameEnd($sql, $offset);
                }
                $offset += strlen($part);
            }
        }
        if ($close !== '') {
            self::checkJoin($previous, $close, $dialect);
            if ($identifiers && $offset > $checked) {
                SqlIdentifiers::joinedNameEnd($sql, $offset);
            }
        }
        return $sql;
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    private static function checkJoin(string $left, string $right, string $dialect): string
    {
        if ($left === '' || str_contains(SqlLexicalRules::AFTER_PARAMETER, $right[0])) {
            return $right;
        }
        // Keep enough context for a path or cast split over three fragments.
        if ($right === '.' && SqlLexer::trailingParameter($left) !== null) {
            return $left . '.';
        }
        if (SqlLexer::parameterAtJoin($left, $right, $dialect, checkCombined: false) !== null) {
            throw new \RuntimeException('Text substitution changes a SQL parameter. Separate the parameter from adjacent text');
        }
        if ($right === ':' && str_ends_with($left, ':')) {
            return '::';
        }
        if ($right === '$') {
            return $left[-1] . '$';
        }
        return $right;
    }

    /**
     * Preserve the contents of a potential literal until the target is known.
     * @param 'portable'|'standard'|'mysql'|'sqlite'|null $mode
     */
    public static function normalizeTemplate(string $sql, ?string $mode): string
    {
        return $mode === null && SqlLexicalRules::hasVariableSpans($sql)
            ? trim($sql) : self::normalizeSql($sql, $mode ?? 'portable');
    }

    /**
     * Parse portable comments before collecting mapper parameters. The planner
     * then specializes ambiguous operators for each supported comment style.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function stripLineComments(string $sql, string $dialect = 'portable'): string
    {
        if (!str_contains($sql, '--') && ($dialect !== 'mysql' || !str_contains($sql, '#'))) {
            return $sql;
        }
        $out = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, SqlScan::Comments, $dialect) as $offset => $comment) {
            $out .= substr($sql, $start, $offset - $start) . ' ';
            $start = $offset + strlen($comment);
        }
        return $start === 0 ? $sql : $out . substr($sql, $start);
    }

    /**
     * SQL supplied at runtime can contain dollar literals the compiler never
     * saw. Only decode PDO's escaped operators in code outside protected spans.
     * @internal
     */
    public static function specializePostgresSql(string $sql, bool $unescapeOperators): string
    {
        if (!$unescapeOperators && !SqlLexicalRules::mayHaveDollarQuote($sql)) {
            return $sql;
        }
        $out = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, SqlScan::Spans, 'standard') as $at => $span) {
            if (!$unescapeOperators && $span[0] !== '$') {
                continue;
            }
            $code = substr($sql, $start, $at - $start);
            $out .= $unescapeOperators ? str_replace('??', '?', $code) : $code;
            $out .= $span[0] === '$' ? self::postgresDollarLiteral($span, forPdo: true) : $span;
            $start = $at + strlen($span);
        }
        $tail = substr($sql, $start);
        return $out . ($unescapeOperators ? str_replace('??', '?', $tail) : $tail);
    }

    /**
     * PDO_PGSQL can skip the closing dollar tag after comment syntax or a
     * nested tag, losing every subsequent bind. Keep the bytes in an escape
     * string in those cases. PDO also deprecates ?? inside a dollar literal.
     * Handle that spelling at the driver boundary to keep the compiled SQL
     * and its cache key unchanged. Only rewrite complete lexer tokens.
     * @internal
     */
    public static function postgresDollarLiteral(string $span, bool $forPdo = false): string
    {
        $end = strpos($span, '$', 1);
        if ($end === false) {
            return $span;
        }
        $size = $end + 1;
        if (strlen($span) < 2 * $size || !str_ends_with($span, substr($span, 0, $size))) {
            return $span;
        }
        $body = substr($span, $size, -$size);
        if (!str_contains($body, '--') && !str_contains($body, '/*')
            && !str_contains($body, '$') && (!$forPdo || !str_contains($body, '??'))) {
            return $span;
        }
        return "E'" . strtr($body, ["\\" => "\\\\", "'" => "''"]) . "'";
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    private static function plainCode(string $sql, string $dialect): bool
    {
        return strpbrk($sql, "'\"`/$-") === false
            && ($dialect !== 'mysql' || !str_contains($sql, '#'))
            && ($dialect !== 'sqlite' || !str_contains($sql, '['));
    }

    /**
     * Apply a transformation only between quoted literals, identifiers and comments.
     * @internal
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     * @param callable(string):string $transform
     */
    public static function mapSqlCode(string $sql, callable $transform, string $dialect = 'portable'): string
    {
        return self::plainCode($sql, $dialect) ? $transform($sql) : self::mapSpans($sql, $transform, $dialect);
    }

    /**
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     * @param callable(string):string $transform
     */
    private static function mapSpans(string $sql, callable $transform, string $dialect): string
    {
        $out = '';
        $pos = 0;
        foreach (SqlLexer::scan($sql, SqlScan::Spans, $dialect) as $offset => $span) {
            if ($pos < $offset) {
                $code = substr($sql, $pos, $offset - $pos);
                // Replacing the newline between two parts of one literal changes its syntax.
                $continuation = ($dialect === 'standard' || $dialect === 'portable')
                    && $span[0] === "'" && $pos > 0 && $sql[$pos - 1] === "'"
                    && SqlLexicalRules::continuedQuote($sql, $pos) === $offset;
                $out .= $continuation ? $code : $transform($code);
            }
            $out .= $span;
            $pos = $offset + strlen($span);
        }
        return $pos === strlen($sql) ? $out : $out . $transform(substr($sql, $pos));
    }

    /**
     * Collapse SQL whitespace without changing the contents of quoted spans.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function normalizeSql(string $sql, string $dialect = 'portable'): string
    {
        // An optional branch can leave just a comment, e.g. an omitted foreach item.
        $start = strspn($sql, " \t\n\r\v\f");
        if (isset($sql[$start]) && str_contains('/-#', $sql[$start])
            && trim(SqlBoundaries::codeMask($sql, $dialect)) === '') {
            return '';
        }
        // Isolated ASCII spaces need no rewriting, even inside quotes.
        if (preg_match('/\s{2}|[^\S ]/', $sql) === 0) {
            return trim($sql);
        }
        // Leave dialect-specific line boundaries to the server. A collapsed newline can
        // turn a predicate into part of a PostgreSQL --comment or a MySQL # comment.
        if ((str_contains($sql, "\n") || str_contains($sql, "\r")) && SqlBoundaries::mayContainLineComment($sql, $dialect)) {
            return trim($sql);
        }

        return trim(self::plainCode($sql, $dialect)
            ? self::collapseSpaces($sql)
            : self::mapSpans($sql, self::collapseSpaces(...), $dialect));
    }

    private static function collapseSpaces(string $part): string
    {
        return preg_replace('/\s+/', ' ', $part)
            ?? throw new \RuntimeException('Cannot normalize SQL whitespace: ' . preg_last_error_msg());
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    public static function applyWhere(string $sql, string $dialect = 'portable'): string
    {
        [$head, $sql, $tail] = SqlBoundaries::fragmentEdges($sql, $dialect);
        while (preg_match('/^(?:AND|OR)(?![\w$])\s*/i', $sql, $match) === 1) {
            $sql = substr($sql, strlen($match[0]));
        }
        return $sql === '' ? '' : 'WHERE ' . $head . $sql . $tail;
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    public static function applySet(string $sql, string $dialect = 'portable'): string
    {
        [$head, $sql, $tail] = SqlBoundaries::fragmentEdges($sql, $dialect);
        $sql = trim($sql, ", \t\r\n\v\f");
        return $sql === '' ? '' : 'SET ' . $head . $sql . $tail;
    }

    /**
     * @param string[] $prefixOverrides
     * @param string[] $suffixOverrides
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function applyTrim(
        string $sql,
        ?string $prefix,
        ?string $suffix,
        array $prefixOverrides,
        array $suffixOverrides,
        string $dialect = 'portable',
    ): string {
        [$head, $sql, $tail] = SqlBoundaries::fragmentEdges($sql, $dialect);
        if ($sql === '') {
            return '';
        }
        foreach ($prefixOverrides as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
        $boundary = preg_match('/\w$/', $token) === 1 ? '(?![\w$])' : '';
            $pattern = '/^' . preg_quote($token, '/') . $boundary . '/i';
            if (preg_match($pattern, $sql) === 1) {
                $rest = substr($sql, strlen($token));
                if (str_ends_with($token, ':') && SqlLexer::parameterAtJoin($token, $rest, $dialect) !== null) {
                    throw new \InvalidArgumentException('prefixOverrides cannot remove the colon of a SQL parameter');
                }
                $sql = ltrim($rest);
                break;
            }
        }
        foreach ($suffixOverrides as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
        $boundary = preg_match('/^\w/', $token) === 1 ? '(?<![\w$.:])' : '';
            $pattern = '/' . $boundary . preg_quote($token, '/') . '$/i';
            if (preg_match($pattern, $sql) === 1) {
                $rest = substr($sql, 0, -strlen($token));
                if ($token[0] === '.' && SqlLexer::parameterAtJoin($rest, $token) !== null) {
                    throw new \InvalidArgumentException('suffixOverrides cannot remove the property of a SQL parameter');
                }
                $sql = rtrim($rest);
                break;
            }
        }
        $sql = trim($sql);
        if ($sql === '') {
            return '';
        }
        $sql = $head . $sql . $tail;
        if ($prefix !== null && $prefix !== '') {
            $sql = $prefix . ' ' . $sql;
        }
        if ($suffix !== null && $suffix !== '') {
            $sql = $sql . ' ' . $suffix;
        }
        return trim($sql);
    }
}
