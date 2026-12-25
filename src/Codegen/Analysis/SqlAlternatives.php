<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Sql\SqlDml;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlScan;

/**
 * @internal Compile-time analysis only. Never execute these fragments.
 * @extends SqlVisitor<list<string>|null>
 */
final class SqlAlternatives extends SqlVisitor
{
    // Bound work on independent conditions. Unknown is safer than dropping an alternative.
    private const int LIMIT = 32;
    // Keep the position through enclosing conditions and trims. XML cannot contain this byte.
    private const string OMITTED = "\x01";

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $mode */
    private function __construct(private readonly string $mode, private readonly bool $targetsOnly = false) {}

    /**
     * @param 'portable'|'standard'|'mysql'|'sqlite' $mode
     * @param SqlNode[] $nodes
     * @return list<string>|null
     */
    public static function expand(array $nodes, string $mode = 'portable'): ?array
    {
        return (new self($mode))->combinations($nodes);
    }

    /**
     * Only for proving assignment targets. The caller excludes raw substitutions.
     * Repeatable fragments and identifiers may be omitted only inside the outer
     * WHERE. Never use these variants for key bindings.
     * @param list<SqlNode> $nodes
     * @param 'portable'|'standard'|'mysql'|'sqlite' $mode
     * @return list<SqlDml>|null
     */
    public static function forUpdateTargets(array $nodes, string $mode, string $head = ''): ?array
    {
        $visitor = new self($mode, targetsOnly: true);
        $prefixes = [$head];
        $tail = '';
        foreach ($nodes as $i => $node) {
            $next = $visitor->append($prefixes, $node);
            if ($next === null) {
                // Retain parentheses surrounding a loop and the final statement terminator.
                $fixed = $visitor->fixedPredicate(array_slice($nodes, $i));
                if ($fixed === null) {
                    return null;
                }
                $tail = self::OMITTED . $fixed;
                break;
            }
            $prefixes = $next;
        }
        $writes = [];
        foreach ($prefixes as $prefix) {
            $sql = $prefix . $tail;
            $omitted = strpos($sql, self::OMITTED);
            // Do not create a keyword boundary by adding spaces around an identifier.
            $write = SqlDml::parse(str_replace(self::OMITTED, 'x', $sql), $mode);
            // Every variant must reach its outer WHERE before the first omitted node.
            if ($write?->kind !== 'UPDATE'
                || ($omitted !== false && ($write->whereOffset === null || $write->whereOffset >= $omitted))) {
                return null;
            }
            $writes[] = $write;
        }
        return $writes;
    }

    /**
     * @param SqlNode[] $nodes
     * @return list<string>|null
     */
    private function combinations(array $nodes): ?array
    {
        $prefixes = [''];
        foreach ($nodes as $node) {
            $prefixes = $this->append($prefixes, $node);
            if ($prefixes === null) {
                return null;
            }
        }
        return $prefixes;
    }

    /**
     * @param list<string> $prefixes
     * @return list<string>|null
     */
    private function append(array $prefixes, SqlNode $node): ?array
    {
        $suffixes = $this->visit($node);
        if ($suffixes === null || count($prefixes) * count($suffixes) > self::LIMIT) {
            $suffixes = $this->targetsOnly ? $this->boundedWhere($prefixes, $node, $suffixes) : null;
            if ($suffixes === null) {
                return null;
            }
        }
        $next = [];
        foreach ($prefixes as $prefix) {
            foreach ($suffixes as $suffix) {
                $next[] = $prefix . $suffix;
            }
        }
        return array_values(array_unique($next));
    }

    /**
     * Avoid multiplying SET variants by predicates. Keep the empty path if
     * possible, since assignments can still follow it. Every non-empty path
     * must start with an outer WHERE and stay within the same statement.
     * @param list<string> $prefixes
     * @param list<string>|null $suffixes
     * @return list<string>|null
     */
    private function boundedWhere(array $prefixes, SqlNode $node, ?array $suffixes): ?array
    {
        if ($node instanceof SqlWhereNode) {
            $fixed = $this->fixedPredicate($node->getChildren());
            if ($fixed === null) {
                return null;
            }
            $where = SqlFragments::applyWhere($fixed, $this->mode);
        } elseif ($suffixes !== null && $this->staysInStatement($node)) {
            $where = $suffixes[0];
            foreach ($suffixes as $suffix) {
                if (trim($suffix) === '') {
                    $where = '';
                    continue;
                }
                $sql = str_replace(self::OMITTED, 'x', $suffix);
                if (SqlLexer::scan($sql, SqlScan::Dml, $this->mode)->current() !== 'WHERE') {
                    return null;
                }
            }
        } else {
            return null;
        }
        // Defer the outer-clause check through enclosing branches if there is room.
        if (count($prefixes) * 2 <= self::LIMIT) {
            return [$where, 'WHERE ' . self::OMITTED];
        }
        foreach ($prefixes as $prefix) {
            if (SqlDml::parse($prefix . 'WHERE ?', $this->mode)?->whereOffset !== strlen($prefix)) {
                return null;
            }
        }
        return [$where];
    }

    protected function text(SqlTextNode $node): ?array
    {
        $sql = $node->getSql();
        if ($node->getTextParams() === []) {
            return [$sql];
        }
        if (!$this->targetsOnly) {
            return null;
        }
        $out = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, SqlScan::TextParameters, $this->mode) as $at => $name) {
            $out .= substr($sql, $start, $at - $start) . self::OMITTED;
            $start = $at + strlen($name) + 3;
        }
        return $start === 0 ? null : [$out . substr($sql, $start)];
    }

    protected function bind(SqlBindNode $node): array
    {
        return [''];
    }

    protected function condition(SqlIfNode $node): ?array
    {
        $body = $this->combinations($node->getChildren());
        return $body === null ? null : ['', ...$body];
    }

    protected function choice(SqlChooseNode $node): ?array
    {
        $choices = $this->combinations($node->getOtherwise() ?? []);
        foreach ($node->getWhens() as $when) {
            $body = $this->combinations($when->getChildren());
            if ($choices === null || $body === null || count($choices) + count($body) > self::LIMIT) {
                return null;
            }
            array_push($choices, ...$body);
        }
        return $choices;
    }

    protected function loop(SqlForeachNode $node): ?array
    {
        if (!$this->targetsOnly || !$this->staysInStatement($node)) {
            return null;
        }
        // Only the items repeat. The opening can supply WHERE or another assignment.
        $loop = $node->getOpen() . self::OMITTED . $node->getClose();
        $empty = $node->getEmptySql();
        if ($empty !== null) {
            $alternative = $this->text($empty);
            return $alternative === null ? null : [$loop, ...$alternative];
        }
        // An error emits no SQL. NULL uses the same delimiters as a non-empty list.
        return $node->getEmptyMode() === 'skip' ? ['', $loop] : [$loop];
    }

    protected function clause(SqlSetNode|SqlWhereNode|SqlTrimNode $node): ?array
    {
        $body = $this->combinations($node->getChildren());
        return $body === null ? null : array_map(fn(string $text): string => self::wrap($node, $text, $this->mode), $body);
    }

    /**
     * Only a mandatory predicate can separate SET from the rest of the statement.
     * Its final literal can contain the terminator, which SqlDml checks with the tail.
     * No variable part of a large predicate or loop may start another statement.
     * @param SqlNode[] $nodes
     */
    private function fixedPredicate(array $nodes): ?string
    {
        $fixed = '';
        foreach ($nodes as $i => $node) {
            if ($node instanceof SqlTextNode) {
                $text = $this->text($node);
                if ($text === null) {
                    return null;
                }
                $fixed .= $text[0];
                if ($i === array_key_last($nodes)) {
                    return $fixed;
                }
            }
            if (!$this->staysInStatement($node)) {
                return null;
            }
        }
        return $fixed;
    }

    private function staysInStatement(SqlNode $root): bool
    {
        foreach (SqlTree::nodes([$root]) as $node) {
            $fragments = match (true) {
                $node instanceof SqlTextNode => $this->text($node),
                $node instanceof SqlForeachNode => [$node->getOpen(), $node->getSeparator(), $node->getClose()],
                $node instanceof SqlTrimNode => [$node->getPrefix(), $node->getSuffix()],
                default => [],
            };
            if ($fragments === null) {
                return false;
            }
            foreach ($fragments as $sql) {
                foreach (SqlLexer::scan($sql ?? '', SqlScan::Dml, $this->mode) as $token) {
                    if ($token === ';' || $token === SqlLexer::AMBIGUOUS) {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $mode */
    public static function wrap(SqlSetNode|SqlWhereNode|SqlTrimNode $node, string $text, string $mode = 'portable'): string
    {
        return match (true) {
            $node instanceof SqlSetNode => SqlFragments::applySet($text, $mode),
            $node instanceof SqlWhereNode => SqlFragments::applyWhere($text, $mode),
            default => SqlFragments::applyTrim(
                $text, $node->getPrefix(), $node->getSuffix(), $node->getPrefixOverrides(), $node->getSuffixOverrides(), $mode,
            ),
        };
    }
}
