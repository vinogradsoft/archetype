<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Analysis\PropertyPath;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Runtime\SqlLexer;
use Archetype\Codegen\Runtime\SqlScan;
use Archetype\Database\SqlDialect;

final class SqlTextProcessor
{
    /** @var array<int, string> Placeholder name by byte offset in the original SQL. */
    private array $params = [];
    /** @var array<int, string> */
    private array $textParams = [];
    private int $offset = 0;

    /** @param array<int, ?string> $sources Byte offset of each change of fragment. */
    public static function parse(
        string $sql,
        array $sources = [],
        bool $bounded = false,
        bool $beforeDynamicTag = false,
        ?SqlDialect $dialect = null,
    ): SqlTextNode {
        $bounded = $bounded || $beforeDynamicTag;
        $placeholders = str_contains($sql, '#{') || str_contains($sql, '${');
        // No delimited text or comments. Keep the common path out of the lexer.
        $brackets = str_contains($sql, '[');
        $plain = !$brackets && strpbrk($sql, "'\"`/$-") === false;
        $escapes = !$plain && SqlLexer::hasBackslashQuotes($sql);
        if (!$placeholders && !$escapes && ($plain || (!$bounded && !str_contains($sql, '--')))) {
            return new SqlTextNode($sql, []);
        }

        $reader = new self();
        try {
            if ($plain) {
                $result = $reader->replace($sql, 0);
            } elseif ($escapes || $brackets || self::hasAmbiguousComments($sql)) {
                // A quote may belong to a line comment in just one dialect. Keep the
                // original bytes until the planner knows which placeholders are literals.
                $reader->collectDialectInputs($sql, $bounded, $beforeDynamicTag, $escapes, $dialect);
                $result = $sql;
            } else {
                $spans = SqlLexer::scan($sql, $bounded ? SqlScan::Fragments : SqlScan::Spans);
                $result = $reader->read($sql, $spans, $beforeDynamicTag);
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

    /** @internal A quote or block comment can extend beyond a dialect-specific line comment. */
    public static function hasDialectSensitiveSpans(string $sql): bool
    {
        return str_contains($sql, '[') || SqlLexer::hasBackslashQuotes($sql) || self::hasAmbiguousComments($sql);
    }

    private static function hasAmbiguousComments(string $sql): bool
    {
        return strpbrk($sql, "\r\n") !== false && preg_match('/--\S|#(?!\{)/', $sql) === 1
            && strpbrk($sql, "'\"`/$") !== false;
    }

    /** Preserve declaration order across dialects, even for repeated names. */
    private function collectDialectInputs(
        string $sql,
        bool $bounded,
        bool $beforeDynamicTag,
        bool $escapes,
        ?SqlDialect $target,
    ): void {
        $complete = false;
        // Quotes change whether a name exists at all. Never infer input names
        // from a different string literal when the build already chose its syntax.
        $brackets = str_contains($sql, '[');
        $modes = match (true) {
            $target !== null && ($escapes || $brackets) => [$target->lexerMode()],
            $brackets => ['standard', 'mysql', 'sqlite'],
            default => ['standard', 'mysql'],
        };
        foreach ($modes as $dialect) {
            $check = $bounded || $escapes || ($brackets && $dialect === 'sqlite');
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
            $this->read($sql, $spans, $beforeDynamicTag);
            $complete = true;
        }
        if (!$complete) {
            throw new MappingException('Unclosed SQL quote or comment at a dynamic tag boundary');
        }
        ksort($this->params);
        ksort($this->textParams);
    }

    /** @param iterable<int, string> $spans */
    private function read(string $sql, iterable $spans, bool $beforeDynamicTag): string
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
                throw new MappingException('Unclosed SQL quote or comment at a dynamic tag boundary');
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
