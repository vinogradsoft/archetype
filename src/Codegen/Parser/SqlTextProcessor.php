<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Analysis\PropertyPath;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlScan;

final class SqlTextProcessor
{
    /** @var array<int, string> Placeholder name by byte offset in the original SQL. */
    private array $params = [];
    /** @var array<int, string> */
    private array $textParams = [];
    /** @var array<int, array{string, bool}> Token and whether the boundary matters only on SQLite. */
    private array $ambiguousParams = [];
    private int $offset = 0;

    /**
     * @param array<int, ?string> $sources Byte offset of each change of fragment.
     * @param non-empty-list<'standard'|'mysql'|'sqlite'>|null $modes
     */
    public static function parse(
        string $sql,
        array $sources = [],
        bool $bounded = false,
        bool $beforeDynamicTag = false,
        ?SqlDialect $dialect = null,
        ?array $modes = null,
    ): SqlTextNode {
        // Report a broken placeholder such as #{id}$suffix before interpreting
        // the suffix as a second input. Both checks need the original text.
        $node = self::parsePlaceholders($sql, $sources, $bounded || $beforeDynamicTag, $beforeDynamicTag, $dialect, $modes);
        self::assertNoDriverParameters($sql, $dialect, $modes, $sources);
        return $node;
    }

    /**
     * @param array<int, ?string> $sources
     * @param non-empty-list<'standard'|'mysql'|'sqlite'>|null $modes
     */
    private static function parsePlaceholders(
        string $sql,
        array $sources,
        bool $bounded,
        bool $beforeDynamicTag,
        ?SqlDialect $dialect,
        ?array $modes,
    ): SqlTextNode {
        $placeholders = str_contains($sql, '#{') || str_contains($sql, '${');
        // No delimited text or comments. Keep the common path out of the lexer.
        $plain = strpbrk($sql, "'\"`/$-[") === false;
        $pgBlocks = $dialect === SqlDialect::PgSql && str_contains($sql, '/*');
        $fixedDollar = $dialect !== null && SqlLexicalRules::mayHaveDollarQuote($sql);
        $auto = $modes === null ? $dialect === null : count($modes) > 1;
        $nested = !$plain && $auto ? SqlLexer::nestedCommentOffset($sql) : null;
        if (!$placeholders && ($plain || (!$fixedDollar && !$pgBlocks && $nested === null && !$bounded
            && !str_contains($sql, '--') && !SqlLexicalRules::hasBackslashQuotes($sql)))) {
            return new SqlTextNode($sql, []);
        }

        $reader = new self();
        try {
            if ($nested !== null) {
                $reader->offset = $nested;
                throw self::nestedCommentError();
            }
            if ($modes !== null) {
                // The directive limits the possible readers. A placeholder may be
                // part of a quoted name in another mode, so keep the original bytes.
                $readers = SqlLexicalRules::distinctModes($sql, $modes);
                foreach ($readers as $mode) {
                    $reader->read($sql, SqlLexer::scan($sql, SqlScan::Fragments, $mode), $beforeDynamicTag, $bounded);
                }
                if (count($readers) > 1) {
                    $reader->orderInputs();
                }
                $result = $sql;
            } elseif ($plain) {
                $result = $reader->replace($sql, 0);
            } elseif ($fixedDollar) {
                $spans = SqlLexer::scan($sql, SqlScan::Fragments, $dialect->lexerMode());
                $result = $reader->read($sql, $spans, $beforeDynamicTag, $bounded);
            } elseif ($pgBlocks && (!str_contains($sql, '--') || SqlLexer::nestedCommentOffset($sql) !== null)) {
                // Use the PostgreSQL reader directly. Only a dialect-dependent dash
                // expression without nesting still needs the shared method signature.
                $result = $reader->read($sql, SqlLexer::scan($sql, SqlScan::Fragments, 'standard'), $beforeDynamicTag, $bounded);
            } elseif (SqlLexicalRules::hasVariableSpans($sql)) {
                // A quote may belong to a line comment in just one dialect. Keep the
                // original bytes until the planner knows which placeholders are literals.
                $reader->collectDialectInputs($sql, $bounded, $beforeDynamicTag, $dialect);
                $result = $sql;
            } else {
                $spans = SqlLexer::scan($sql, $bounded || $pgBlocks ? SqlScan::Fragments : SqlScan::Spans);
                $result = $reader->read($sql, $spans, $beforeDynamicTag, $bounded);
            }
            if ($reader->ambiguousParams !== []) {
                $reader->assertBoundaries($sql, $dialect, $modes);
            }
        } catch (MappingException $error) {
            throw self::locate($error, $sources, $reader->offset);
        }
        return new SqlTextNode($result, array_values($reader->params), array_values($reader->textParams));
    }

    /** @param non-empty-list<'standard'|'mysql'|'sqlite'>|null $modes */
    private function assertBoundaries(string $sql, ?SqlDialect $dialect, ?array $modes): void
    {
        $modes ??= $dialect === null ? SqlLexicalRules::MODES : [$dialect->lexerMode()];
        $masks = [];
        foreach ($this->ambiguousParams as $at => [$token, $sqliteOnly]) {
            if ($sqliteOnly && !in_array('sqlite', $modes, true)) {
                continue;
            }
            // A shared signature can include names inside a comment of the selected dialect.
            $mode = $sqliteOnly ? 'sqlite' : $dialect?->lexerMode();
            if ($mode !== null) {
                $masks[$mode] ??= SqlBoundaries::codeMask($sql, $mode);
                if ($masks[$mode][$at] !== '#') {
                    continue;
                }
            }
            $this->offset = $at;
            throw $sqliteOnly
                ? self::sqliteSuffixError($token, count($modes) > 1)
                : new MappingException("Separate SQL placeholder '{$token}' from adjacent identifiers or a preceding colon");
        }
    }

    /**
     * Only the original mapper text distinguishes a literal :name from a compiled #{name}.
     * @param non-empty-list<'standard'|'mysql'|'sqlite'>|null $modes
     * @param array<int, ?string> $sources
     */
    public static function assertNoDriverParameters(
        string $sql,
        ?SqlDialect $dialect,
        ?array $modes = null,
        array $sources = [],
        string $context = 'Mapper SQL',
    ): void {
        $positional = str_contains($sql, '?');
        $colon = str_contains($sql, ':');
        $modes ??= $dialect === null ? SqlLexicalRules::MODES : [$dialect->lexerMode()];
        $auto = count($modes) > 1;
        // For ordinary :name alone it suffices to compare quotes and comments.
        // SQLite also binds :::name, even when all dialects agree on the quoted spans.
        if ($auto && $colon && !$positional && !SqlLexicalRules::mayHaveSqliteColonName($sql)
            && !SqlLexicalRules::mayHaveParameterPrefix($sql, 'portable')) {
            $modes = SqlLexicalRules::distinctModes($sql, $modes);
        }
        foreach ($modes as $mode) {
            if (!$positional && !$colon && !SqlLexicalRules::mayHaveParameterPrefix($sql, $mode)) {
                continue;
            }
            foreach (SqlLexer::scan($sql, SqlScan::MapperParameters, $mode) as $at => $name) {
                throw self::locate(self::driverParameterError($sql[$at] . $name, $auto, $context), $sources, $at);
            }
        }
    }

    public static function driverParameterError(string $marker, bool $auto, string $context = 'Mapper SQL'): MappingException
    {
        $name = substr($marker, 1);
        $input = preg_match('/^' . SqlLexer::PLACEHOLDER_NAME . '$/D', $name) === 1 ? $name : 'value';
        $message = "{$context} uses '{$marker}' directly. Declare the input as '#{{$input}}' in the SQL body";
        if ($marker[0] === '?') {
            return new MappingException($message . ". For PostgreSQL operators use '??' with --dialect pg");
        }
        if ($auto && $marker[0] === '$' && ctype_digit($name[0])) {
            return new MappingException($message . '. PostgreSQL and SQLite support numbered parameters.'
                . ' For a MySQL identifier select --dialect mysql or --dialect mariadb');
        }
        $hint = match ($marker[0]) {
            '@' => 'For session variables select --dialect mysql or --dialect mariadb',
            '#' => 'For hash comments select --dialect mysql or --dialect mariadb',
            '$' => 'For PostgreSQL dollar quoting select --dialect pg',
            default => null,
        };
        if ($auto && $hint !== null) {
            $message .= ". In auto mode SQLite treats this as a parameter. {$hint}";
        }
        return new MappingException($message);
    }

    public static function sqliteSuffixError(string $token, bool $auto): MappingException
    {
        $message = "SQLite reads the suffix after '{$token}' as part of the parameter name. Use CAST({$token} AS INTEGER)";
        return new MappingException($auto ? $message . ' or select --dialect pg for PostgreSQL casts' : $message);
    }

    /** @param array<int, ?string> $sources */
    private static function locate(MappingException $error, array $sources, int $offset): MappingException
    {
        $fragment = null;
        foreach ($sources as $at => $id) {
            if ($at > $offset) {
                break;
            }
            $fragment = $id;
        }
        return $fragment === null ? $error : $error->inFragment($fragment);
    }

    public static function nestedCommentError(): MappingException
    {
        return new MappingException('Nested SQL block comment in auto mode. Select --dialect pg or flatten the comment');
    }

    private function collectDialectInputs(
        string $sql,
        bool $bounded,
        bool $beforeDynamicTag,
        ?SqlDialect $target,
    ): void {
        $complete = false;
        // Quotes change whether a name exists at all. Never infer input names
        // from a different string literal when the build already chose its syntax.
        $sqliteSpecific = SqlLexicalRules::variesOnSqlite($sql);
        $escapes = SqlLexicalRules::hasBackslashQuotes($sql);
        $modes = match (true) {
            $target !== null && ($escapes || $sqliteSpecific) => [$target->lexerMode()],
            $sqliteSpecific => SqlLexicalRules::MODES,
            default => ['standard', 'mysql'],
        };
        foreach ($modes as $dialect) {
            $check = $bounded || $escapes || ($sqliteSpecific && $dialect === 'sqlite')
                || ($target === SqlDialect::PgSql && $dialect === 'standard' && str_contains($sql, '/*'));
            $spans = SqlLexer::scan($sql, $check ? SqlScan::Fragments : SqlScan::Spans, $dialect);
            if ($check) {
                $spans = iterator_to_array($spans);
                $at = array_search(SqlLexer::AMBIGUOUS, $spans, true);
                if ($at !== false) {
                    $this->offset = $at;
                    if ($target?->lexerMode() === $dialect) {
                        $where = $bounded ? ' at a dynamic tag boundary' : '';
                        throw new MappingException("Unclosed SQL quote or comment{$where} with {$dialect} escaping");
                    }
                    if ($escapes && $target === null) {
                        throw new MappingException(
                            "Unclosed SQL quote or comment with {$dialect} escaping. Select --dialect or bind the value"
                        );
                    }
                    continue;
                }
            }
            $this->read($sql, $spans, $beforeDynamicTag, $bounded);
            $complete = true;
        }
        if (!$complete) {
            throw new MappingException('Unclosed SQL quote or comment at a dynamic tag boundary');
        }
        $this->orderInputs();
    }

    /** Preserve declaration order across dialects, even for repeated names. */
    private function orderInputs(): void
    {
        ksort($this->params);
        ksort($this->textParams);
    }

    /** @param iterable<int, string> $spans */
    private function read(string $sql, iterable $spans, bool $beforeDynamicTag, bool $bounded): string
    {
        $result = '';
        $start = 0;
        foreach ($spans as $at => $span) {
            if ($at > $start) {
                $result .= $this->replace(substr($sql, $start, $at - $start), $start);
            }
            $comment = $span[0] === '-' || $span[0] === '#';
            $start = $at + strlen($span);
            if ($span === SqlLexer::AMBIGUOUS || ($beforeDynamicTag && $comment && $start === strlen($sql))) {
                $this->offset = $at;
                $where = $bounded ? ' at a dynamic tag boundary' : '';
                throw new MappingException("Unclosed SQL quote or comment{$where}");
            }
            $result .= $comment ? ' ' : $span;
        }
        $code = $start === 0 ? $sql : substr($sql, $start);
        return $result . $this->replace($code, $start);
    }

    private function replace(string $code, int $base): string
    {
        if (!str_contains($code, '#{') && !str_contains($code, '${')) {
            return $code;
        }
        $count = preg_match_all(
            '/[#$]\{(?:(' . SqlLexer::PLACEHOLDER_NAME . ')\})?/', $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        );
        if ($count === false) {
            throw new MappingException('Cannot parse SQL placeholders: ' . preg_last_error_msg());
        }
        $result = '';
        $start = 0;
        foreach ($matches as $match) {
            [$token, $at] = $match[0];
            $this->offset = $base + $at;
            if (!isset($match[1])) {
                throw new MappingException('Malformed ' . $token . '...} placeholder, expected name or name.property');
            }
            $name = $match[1][0];
            $text = $token[0] === '$';
            if (str_contains($name, '.')) {
                PropertyPath::split($name, $text ? 'text placeholder' : 'SQL placeholder');
            }
            if ($text) {
                $this->textParams[$this->offset] = $name;
                continue;
            }
            $end = $at + strlen($token);
            if (!SqlLexer::hasParameterBoundaries($code, $at, $end)) {
                $this->ambiguousParams[$this->offset] = [$token, false];
            } elseif (SqlLexer::sqliteParameterSuffix($code, $end)) {
                $this->ambiguousParams[$this->offset] = [$token, true];
            }
            $this->params[$this->offset] = $name;
            $result .= substr($code, $start, $at - $start) . ':' . $name;
            $start = $end;
        }
        return $start === 0 ? $code : $result . substr($code, $start);
    }
}
