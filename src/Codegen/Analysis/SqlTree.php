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

/**
 * @internal Depth-first traversal including the alternative for empty lists.
 * @extends SqlVisitor<list<SqlNode[]>>
 */
final class SqlTree extends SqlVisitor
{
    /**
     * @param SqlNode[] $nodes
     * @return \Generator<int, SqlNode>
     */
    public static function nodes(array $nodes, bool $enterLoops = true): \Generator
    {
        yield from (new self())->walk($nodes, $enterLoops);
    }

    /**
     * @param SqlNode[] $nodes
     * @return \Generator<int, SqlNode>
     */
    private function walk(array $nodes, bool $enterLoops): \Generator
    {
        foreach ($nodes as $node) {
            yield $node;
            if (!$enterLoops && $node instanceof SqlForeachNode) {
                continue;
            }
            foreach ($this->visit($node) as $children) {
                yield from $this->walk($children, $enterLoops);
            }
        }
    }

    /**
     * @param SqlNode[] $nodes
     * @return \Generator<int, SqlTextNode>
     */
    public static function textNodes(array $nodes): \Generator
    {
        foreach (self::nodes($nodes) as $node) {
            if ($node instanceof SqlTextNode) {
                yield $node;
            }
        }
    }

    protected function text(SqlTextNode $node): array
    {
        return [];
    }

    protected function bind(SqlBindNode $node): array
    {
        return [];
    }

    protected function condition(SqlIfNode $node): array
    {
        return [$node->getChildren()];
    }

    protected function choice(SqlChooseNode $node): array
    {
        $branches = [];
        foreach ($node->getWhens() as $when) {
            $branches[] = $when->getChildren();
        }
        if ($node->getOtherwise() !== null) {
            $branches[] = $node->getOtherwise();
        }
        return $branches;
    }

    protected function loop(SqlForeachNode $node): array
    {
        $empty = $node->getEmptySql();
        return $empty === null ? [$node->getChildren()] : [$node->getChildren(), [$empty]];
    }

    protected function clause(SqlSetNode|SqlWhereNode|SqlTrimNode $node): array
    {
        return [$node->getChildren()];
    }
}
