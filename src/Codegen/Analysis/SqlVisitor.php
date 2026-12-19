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
use Archetype\Codegen\MappingException;

/**
 * @internal Exhaustive dispatch outside the IR. Visitors control order, scopes and short-circuiting.
 * @template T
 */
abstract class SqlVisitor
{
    /** @return T */
    final protected function visit(SqlNode $node): mixed
    {
        return match (true) {
            $node instanceof SqlTextNode => $this->text($node),
            $node instanceof SqlBindNode => $this->bind($node),
            $node instanceof SqlIfNode => $this->condition($node),
            $node instanceof SqlChooseNode => $this->choice($node),
            $node instanceof SqlForeachNode => $this->loop($node),
            $node instanceof SqlWhereNode, $node instanceof SqlSetNode, $node instanceof SqlTrimNode => $this->clause($node),
            default => throw new MappingException('Unsupported SQL node ' . $node::class),
        };
    }

    /** @return T */
    abstract protected function text(SqlTextNode $node): mixed;

    /** @return T */
    abstract protected function bind(SqlBindNode $node): mixed;

    /** @return T */
    abstract protected function condition(SqlIfNode $node): mixed;

    /** @return T */
    abstract protected function choice(SqlChooseNode $node): mixed;

    /** @return T */
    abstract protected function loop(SqlForeachNode $node): mixed;

    /** @return T */
    abstract protected function clause(SqlSetNode|SqlWhereNode|SqlTrimNode $node): mixed;
}
