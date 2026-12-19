<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\FieldAssignments;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;

/**
 * @internal An entire folded UPDATE, or individual SET clauses outside loops.
 * @phpstan-import-type FieldPart from FieldAssignments
 * @phpstan-type FieldUpdate array{head: SqlTextNode, parts: non-empty-list<FieldPart>, separator: string, tail: SqlTextNode}
 */
final readonly class FieldSetPlan
{
    /**
     * @param FieldUpdate|null $update
     * @param list<array{SqlSetNode, non-empty-list<FieldPart>}> $clauses
     */
    public function __construct(public ?array $update, private array $clauses) {}

    /** @return non-empty-list<FieldPart>|null */
    public function partsFor(SqlSetNode $node): ?array
    {
        foreach ($this->clauses as [$set, $parts]) {
            if ($node === $set) {
                return $parts;
            }
        }
        return null;
    }
}
