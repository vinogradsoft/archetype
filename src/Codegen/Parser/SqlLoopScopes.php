<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Analysis\SqlVisitor;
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

/**
 * @internal Give each occurrence of a parsed loop its own scope, innermost first.
 * @extends SqlVisitor<SqlNode>
 */
final class SqlLoopScopes extends SqlVisitor
{
    private int $last = 0;

    public function next(): int
    {
        return ++$this->last;
    }

    public function instantiate(SqlNode $node): SqlNode
    {
        return $this->visit($node);
    }

    protected function text(SqlTextNode $node): SqlTextNode
    {
        return $node;
    }

    protected function bind(SqlBindNode $node): SqlBindNode
    {
        return $node;
    }

    protected function condition(SqlIfNode $node): SqlIfNode
    {
        return new SqlIfNode($node->getTest(), array_map($this->visit(...), $node->getChildren()));
    }

    protected function choice(SqlChooseNode $node): SqlChooseNode
    {
        $whens = [];
        foreach ($node->getWhens() as $when) {
            $whens[] = new SqlWhenNode($when->getTest(), array_map($this->visit(...), $when->getChildren()));
        }
        $otherwise = $node->getOtherwise();
        return new SqlChooseNode($whens, $otherwise === null ? null : array_map($this->visit(...), $otherwise));
    }

    protected function loop(SqlForeachNode $node): SqlForeachNode
    {
        $children = array_map($this->visit(...), $node->getChildren());
        return $node->withBody($children, $node->getEmptySql(), $this->next());
    }

    protected function clause(SqlWhereNode|SqlSetNode|SqlTrimNode $node): SqlNode
    {
        return $node->withChildren(array_map($this->visit(...), $node->getChildren()));
    }
}
