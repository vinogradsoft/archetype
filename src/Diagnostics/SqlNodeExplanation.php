<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhenNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;

/** @internal Selected fragments before evaluating tests or allocating per-iteration placeholders. */
final class SqlNodeExplanation
{
    /**
     * @param (SqlNode|SqlWhenNode)[] $nodes
     * @return list<array<string,mixed>>
     */
    public static function describe(array $nodes): array
    {
        $result = [];
        foreach ($nodes as $node) {
            $result[] = self::node($node);
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private static function node(SqlNode|SqlWhenNode $node): array
    {
        return match (true) {
            $node instanceof SqlTextNode => [
                'kind' => 'text', 'template' => $node->getSql(),
                'inputs' => $node->getParams(), 'textInputs' => $node->getTextParams(),
            ],
            $node instanceof SqlBindNode => [
                'kind' => 'bind', 'name' => $node->getName(),
                'expression' => $node->getExpr()->getPhp(), 'inputs' => $node->getExpr()->getParams(),
            ],
            $node instanceof SqlIfNode, $node instanceof SqlWhenNode => [
                'kind' => $node instanceof SqlIfNode ? 'if' : 'when',
                'test' => $node->getTest()->getPhp(), 'inputs' => $node->getTest()->getParams(),
                'children' => self::describe($node->getChildren()),
            ],
            $node instanceof SqlChooseNode => [
                'kind' => 'choose', 'when' => self::describe($node->getWhens()),
                'otherwise' => $node->getOtherwise() === null ? null : self::describe($node->getOtherwise()),
            ],
            $node instanceof SqlForeachNode => [
                'kind' => 'foreach', 'collection' => $node->getCollection(),
                'item' => $node->getItem(), 'index' => $node->getIndex(),
                'open' => $node->getOpen(), 'separator' => $node->getSeparator(), 'close' => $node->getClose(),
                'emptyMode' => $node->getEmptyMode(),
                'empty' => $node->getEmptySql() === null ? null : self::node($node->getEmptySql()),
                'children' => self::describe($node->getChildren()),
            ],
            $node instanceof SqlTrimNode => [
                'kind' => 'trim', 'prefix' => $node->getPrefix(), 'suffix' => $node->getSuffix(),
                'prefixOverrides' => $node->getPrefixOverrides(), 'suffixOverrides' => $node->getSuffixOverrides(),
                'children' => self::describe($node->getChildren()),
            ],
            $node instanceof SqlSetNode, $node instanceof SqlWhereNode => [
                'kind' => $node instanceof SqlSetNode ? 'set' : 'where',
                'children' => self::describe($node->getChildren()),
            ],
            default => throw new \LogicException('Unsupported SQL node ' . $node::class),
        };
    }
}
