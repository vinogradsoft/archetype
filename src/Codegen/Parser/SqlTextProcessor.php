<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Analysis\PropertyPath;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\MappingException;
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
        $bounded = $bounded || $beforeDynamicTag;
        $placeholders = str_contains($sql, '#{') || str_contains($sql, '${');
        // No delimited text or comments. Keep the common path out of the lexer.
        $plain = strpbrk($sql, "'\"`/$-[") === false;
        $pgBlocks = $dialect === SqlDialect::PgSql && str_contains($sql, '/*');
        $auto = $modes === null ? $dialect === null : count($modes) > 1;
        $nested = !$plain && $auto ? SqlLexer::nestedCommentOffset($sql) : null;
        if (!$placeholders && ($plain || (!$pgBlocks && $nested === null && !$bounded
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
                $modes = SqlLexicalRules::distinctModes($sql, $modes);
                foreach ($modes as $mode) {
                    $reader->read($sql, SqlLexer::scan($sql, SqlScan::Fragments, $mode), $beforeDynamicTag, $bounded);
                }
                if (count($modes) > 1) {
                    $reader->orderInputs();
                }
                $result = $sql;
            } elseif ($plain) {
                $result = $reader->replace($sql, 0);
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
        } catch (MappingException $error) {
            $fragment = null;
            foreach ($sources as $at => $id) {
                if ($at > $reader->offset) {
                    break;
                }
                $fragment = $id;
            }
            throw $fragment === null ? $error : $error->inFragment($fragment);
        }
        return new SqlTextNode($result, array_values($reader->params), array_values($reader->textParams));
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
        $brackets = SqlLexicalRules::variesOnSqlite($sql);
        $escapes = SqlLexicalRules::hasBackslashQuotes($sql);
        $modes = match (true) {
            $target !== null && ($escapes || $brackets) => [$target->lexerMode()],
            $brackets => SqlLexicalRules::MODES,
            default => ['standard', 'mysql'],
        };
        foreach ($modes as $dialect) {
            $check = $bounded || $escapes || ($brackets && $dialect === 'sqlite')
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
            $this->params[$this->offset] = $name;
            $result .= substr($code, $start, $at - $start) . ':' . $name;
            $start = $at + strlen($token);
        }
        return $start === 0 ? $code : $result . substr($code, $start);
    }
}
