<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Dialect\SqlDialect;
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
use Archetype\Codegen\Runtime\SqlLexer;

/** @internal Specialize dynamic SQL without enumerating combinations of conditions. */
final class SqlFragmentPlanner
{
    /** @var array<string, true> */
    private array $required = [];

    public function __construct(private readonly SqlDialect $dialect) {}

    /**
     * Walk backwards so an unused bind never reads a property. Bind names are unique within
     * a statement. A foreach item or index can shadow one only in the body of that loop.
     * @param SqlNode[] $nodes
     * @param array<string, true> $locals
     * @return list<SqlNode>
     */
    public function specialize(array $nodes, array $locals = []): array
    {
        $result = [];
        foreach (array_reverse($nodes) as $node) {
            if ($node instanceof SqlBindNode) {
                if (isset($this->required[$node->getName()])) {
                    $this->requireNames($node->getExpr()->getParams(), $locals);
                    $result[] = $node;
                }
            } elseif ($node instanceof SqlTextNode) {
                $result[] = $this->text($node, $locals);
            } elseif ($node instanceof SqlIfNode) {
                $this->requireNames($node->getTest()->getParams(), $locals);
                $result[] = new SqlIfNode($node->getTest(), $this->specialize($node->getChildren(), $locals));
            } elseif ($node instanceof SqlChooseNode) {
                $whens = [];
                foreach ($node->getWhens() as $when) {
                    $this->requireNames($when->getTest()->getParams(), $locals);
                    $whens[] = new SqlWhenNode($when->getTest(), $this->specialize($when->getChildren(), $locals));
                }
                $otherwise = $node->getOtherwise();
                $result[] = new SqlChooseNode($whens, $otherwise === null ? null : $this->specialize($otherwise, $locals));
            } elseif ($node instanceof SqlForeachNode) {
                $inner = $locals;
                $inner[$node->getItem()] = true;
                if ($node->getIndex() !== null) {
                    $inner[$node->getIndex()] = true;
                }
                $empty = $node->getEmptySql();
                $result[] = new SqlForeachNode(
                    $node->getCollection(), $node->getItem(), $node->getIndex(),
                    $node->getOpen(), $node->getClose(), $node->getSeparator(), $node->getEmptyMode(),
                    $empty === null ? null : $this->text($empty, $locals),
                    $this->specialize($node->getChildren(), $inner), $node->scope,
                );
            } elseif ($node instanceof SqlWhereNode || $node instanceof SqlSetNode || $node instanceof SqlTrimNode) {
                $children = $this->specialize($node->getChildren(), $locals);
                $result[] = match (true) {
                    $node instanceof SqlWhereNode => new SqlWhereNode($children),
                    $node instanceof SqlSetNode => new SqlSetNode($children),
                    default => new SqlTrimNode(
                        $children, $node->getPrefix(), $node->getSuffix(), $node->getPrefixOverrides(), $node->getSuffixOverrides(),
                    ),
                };
            } else {
                throw new \LogicException('Unsupported SQL node ' . $node::class);
            }
        }
        return array_reverse($result);
    }

    /** @param array<string, true> $locals */
    private function text(SqlTextNode $node, array $locals): SqlTextNode
    {
        $sql = $this->dialect->specializeSql($node->getSql());
        if ($sql !== $node->getSql() || SqlLexer::hasBackslashQuotes($sql)) {
            $active = SqlParameterNames::paths($sql, $this->dialect);
            $params = array_values(array_filter($node->getParams(), static fn(string $name): bool => isset($active[$name])));
            $node = new SqlTextNode($sql, $params, SqlParameterNames::textInputs($sql, $node->getTextParams(), $this->dialect));
        }
        $this->requireNames($node->getParams(), $locals);
        $this->requireNames($node->getTextParams(), $locals);
        return $node;
    }

    /**
     * @param string[] $params
     * @param array<string, true> $locals
     */
    private function requireNames(array $params, array $locals): void
    {
        foreach ($params as $param) {
            $name = SqlParameterNames::root($param);
            if (!isset($locals[$name])) {
                $this->required[$name] = true;
            }
        }
    }
}
