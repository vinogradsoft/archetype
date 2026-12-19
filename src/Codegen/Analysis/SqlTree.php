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

/** @internal Traversals that do not need a binding scope or clause boundaries. */
final class SqlTree
{
    /**
     * @param SqlNode[] $nodes
     * @return \Generator<int, SqlTextNode>
     */
    public static function textNodes(array $nodes): \Generator
    {
        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                yield $node;
            } elseif ($node instanceof SqlChooseNode) {
                foreach ($node->getWhens() as $when) {
                    yield from self::textNodes($when->getChildren());
                }
                yield from self::textNodes($node->getOtherwise() ?? []);
            } elseif ($node instanceof SqlIfNode || $node instanceof SqlSetNode || $node instanceof SqlTrimNode
                || $node instanceof SqlWhereNode || $node instanceof SqlForeachNode) {
                yield from self::textNodes($node->getChildren());
                if ($node instanceof SqlForeachNode && $node->getEmptySql() !== null) {
                    yield $node->getEmptySql();
                }
            } elseif (!$node instanceof SqlBindNode) {
                throw new \LogicException('Unsupported SQL node ' . $node::class);
            }
        }
    }
}
