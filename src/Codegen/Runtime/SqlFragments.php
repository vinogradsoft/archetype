<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

final class SqlFragments
{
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
                $out .= $transform(substr($sql, $pos, $offset - $pos));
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
            $boundary = preg_match('/\w$/', $token) ? '(?![\w$])' : '';
            $pattern = '/^' . preg_quote($token, '/') . $boundary . '/i';
            if (preg_match($pattern, $sql) === 1) {
                $sql = ltrim(substr($sql, strlen($token)));
                break;
            }
        }
        foreach ($suffixOverrides as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            $boundary = preg_match('/^\w/', $token) ? '(?<![\w$.:])' : '';
            $pattern = '/' . $boundary . preg_quote($token, '/') . '$/i';
            if (preg_match($pattern, $sql) === 1) {
                $sql = rtrim(substr($sql, 0, -strlen($token)));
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
