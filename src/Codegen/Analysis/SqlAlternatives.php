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
     * Only for proving assignment targets. Omit unbounded conditions inside WHERE
     * if they cannot start another statement. Never use these variants for key bindings.
     * @param SqlNode[] $nodes
     * @param 'portable'|'standard'|'mysql'|'sqlite' $mode
     * @return list<string>|null
     */
    public static function afterSet(array $nodes, string $mode): ?array
    {
        return (new self($mode, targetsOnly: true))->combinations($nodes);
    }

    /**
     * @param SqlNode[] $nodes
     * @return list<string>|null
     */
    private function combinations(array $nodes): ?array
    {
        $prefixes = [''];
        foreach ($nodes as $node) {
            $suffixes = $this->visit($node);
            if ($suffixes === null || count($prefixes) * count($suffixes) > self::LIMIT) {
                return null;
            }
            $next = [];
            foreach ($prefixes as $prefix) {
                foreach ($suffixes as $suffix) {
                    $next[] = $prefix . $suffix;
                }
            }
            $prefixes = array_values(array_unique($next));
        }
        return $prefixes;
    }

    protected function text(SqlTextNode $node): ?array
    {
        return $node->getTextParams() === [] ? [$node->getSql()] : null;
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

    protected function loop(SqlForeachNode $node): null
    {
        // Zero or more iterations cannot prove an old key.
        return null;
    }

    protected function clause(SqlSetNode|SqlWhereNode|SqlTrimNode $node): ?array
    {
        $body = $this->combinations($node->getChildren());
        if ($body === null && $this->targetsOnly && $node instanceof SqlWhereNode) {
            $fixed = $this->fixedPredicate($node);
            $body = $fixed === null ? null : [$fixed];
        }
        return $body === null ? null : array_map(fn(string $text): string => self::wrap($node, $text, $this->mode), $body);
    }

    /**
     * Only a mandatory predicate can separate SET from the rest of the statement.
     * Its final literal can contain the terminator, which SqlDml checks with the tail.
     * No variable part of a large predicate or loop may start another statement.
     */
    private function fixedPredicate(SqlWhereNode $where): ?string
    {
        $nodes = $where->getChildren();
        $fixed = '';
        foreach ($nodes as $i => $node) {
            if ($node instanceof SqlTextNode) {
                $fixed .= $node->getSql();
                if ($i === array_key_last($nodes)) {
                    return $node->getTextParams() === [] ? $fixed : null;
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
