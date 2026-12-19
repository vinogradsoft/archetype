<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\SqlVisitor;
use Archetype\Codegen\Dialect\SqlGrammar;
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
use Archetype\Database\SqlDialect;

/**
 * @internal Specialize dynamic SQL without enumerating combinations of conditions.
 * @extends SqlVisitor<SqlNode|null>
 */
final class SqlFragmentPlanner extends SqlVisitor
{
    /** @var array<string, true> */
    private array $required = [];
    /** @var array<string, true> */
    private array $locals = [];

    public function __construct(private readonly SqlDialect $dialect) {}

    /**
     * Walk backwards so an unused bind never reads a property. Bind names are unique within
     * a statement. A foreach item or index can shadow one only in the body of that loop.
     * @param SqlNode[] $nodes
     * @return list<SqlNode>
     */
    public function specialize(array $nodes): array
    {
        $result = [];
        foreach (array_reverse($nodes) as $node) {
            $specialized = $this->visit($node);
            if ($specialized !== null) {
                $result[] = $specialized;
            }
        }
        return array_reverse($result);
    }

    protected function bind(SqlBindNode $node): ?SqlBindNode
    {
        if (!isset($this->required[$node->getName()])) {
            return null;
        }
        $this->requireNames($node->getExpr()->getParams());
        return $node;
    }

    protected function condition(SqlIfNode $node): SqlIfNode
    {
        $this->requireNames($node->getTest()->getParams());
        return new SqlIfNode($node->getTest(), $this->specialize($node->getChildren()));
    }

    protected function choice(SqlChooseNode $node): SqlChooseNode
    {
        $whens = [];
        foreach ($node->getWhens() as $when) {
            $this->requireNames($when->getTest()->getParams());
            $whens[] = new SqlWhenNode($when->getTest(), $this->specialize($when->getChildren()));
        }
        $otherwise = $node->getOtherwise();
        return new SqlChooseNode($whens, $otherwise === null ? null : $this->specialize($otherwise));
    }

    protected function loop(SqlForeachNode $node): SqlForeachNode
    {
        $empty = $node->getEmptySql();
        $empty = $empty === null ? null : $this->text($empty);
        $outer = $this->locals;
        $this->locals[$node->getItem()] = true;
        if ($node->getIndex() !== null) {
            $this->locals[$node->getIndex()] = true;
        }
        $children = $this->specialize($node->getChildren());
        $this->locals = $outer;
        return new SqlForeachNode(
            $node->getCollection(), $node->getItem(), $node->getIndex(),
            $node->getOpen(), $node->getClose(), $node->getSeparator(), $node->getEmptyMode(),
            $empty, $children, $node->scope,
        );
    }

    protected function clause(SqlWhereNode|SqlSetNode|SqlTrimNode $node): SqlNode
    {
        $children = $this->specialize($node->getChildren());
        return match (true) {
            $node instanceof SqlWhereNode => new SqlWhereNode($children),
            $node instanceof SqlSetNode => new SqlSetNode($children),
            default => new SqlTrimNode(
                $children, $node->getPrefix(), $node->getSuffix(), $node->getPrefixOverrides(), $node->getSuffixOverrides(),
            ),
        };
    }

    protected function text(SqlTextNode $node): SqlTextNode
    {
        $sql = SqlGrammar::specializeSql($node->getSql(), $this->dialect);
        if ($sql !== $node->getSql() || SqlLexer::hasBackslashQuotes($sql) || str_contains($sql, '[')) {
            $active = SqlParameterNames::paths($sql, $this->dialect);
            $params = array_values(array_filter($node->getParams(), static fn(string $name): bool => isset($active[$name])));
            $node = new SqlTextNode($sql, $params, SqlParameterNames::textInputs($sql, $node->getTextParams(), $this->dialect));
        }
        $this->requireNames($node->getParams());
        $this->requireNames($node->getTextParams());
        return $node;
    }

    /**
     * @param string[] $params
     */
    private function requireNames(array $params): void
    {
        foreach ($params as $param) {
            $name = SqlParameterNames::root($param);
            if (!isset($this->locals[$name])) {
                $this->required[$name] = true;
            }
        }
    }
}
