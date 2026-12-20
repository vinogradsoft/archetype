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
use Archetype\Codegen\Runtime\SqlFragments;

/**
 * @internal Static SQL stops at the first dynamic instruction. Validation retains all branches.
 * @extends SqlVisitor<string|null>
 */
final class SqlTemplate extends SqlVisitor
{
    /** @param 'portable'|'standard'|'mysql'|'sqlite'|null $mode */
    private function __construct(private readonly bool $validation, private readonly ?string $mode = null) {}

    /**
     * @param SqlNode[] $nodes
     * @param 'portable'|'standard'|'mysql'|'sqlite'|null $mode
     */
    public static function staticSql(array $nodes, ?string $mode = null): ?string
    {
        return (new self(false, $mode))->render($nodes);
    }

    /** @param SqlNode[] $nodes */
    public static function forValidation(array $nodes): string
    {
        return (new self(true))->render($nodes) ?? throw new \LogicException('Incomplete SQL validation template');
    }

    /** @param SqlNode[] $nodes */
    private function render(array $nodes): ?string
    {
        $sql = '';
        foreach ($nodes as $node) {
            $part = $this->visit($node);
            if ($part === null) {
                return null;
            }
            $sql .= $part;
        }
        if ($this->validation) {
            return $sql;
        }
        return SqlFragments::normalizeTemplate($sql, $this->mode);
    }

    protected function text(SqlTextNode $node): string
    {
        return $node->getSql();
    }

    protected function bind(SqlBindNode $node): ?string
    {
        return $this->validation ? '' : null;
    }

    protected function condition(SqlIfNode $node): ?string
    {
        return $this->validation ? ' ' . $this->render($node->getChildren()) . ' ' : null;
    }

    protected function choice(SqlChooseNode $node): ?string
    {
        if (!$this->validation) {
            return null;
        }
        $sql = '';
        foreach ($node->getWhens() as $when) {
            $sql .= ' ' . $this->render($when->getChildren());
        }
        return $sql . ' ' . $this->render($node->getOtherwise() ?? []) . ' ';
    }

    protected function loop(SqlForeachNode $node): ?string
    {
        return $this->validation
            ? ' ' . $node->getOpen() . $this->render($node->getChildren()) . $node->getClose()
                . ' ' . $node->getEmptySql()?->getSql() . ' '
            : null;
    }

    protected function clause(SqlSetNode|SqlWhereNode|SqlTrimNode $node): ?string
    {
        $inner = $this->render($node->getChildren());
        if ($inner === null) {
            return null;
        }
        if (!$this->validation || $node instanceof SqlTrimNode) {
            $inner = SqlAlternatives::wrap($node, $inner, $this->mode ?? 'portable');
        }
        return $this->validation ? ' ' . $inner . ' ' : $inner;
    }
}
