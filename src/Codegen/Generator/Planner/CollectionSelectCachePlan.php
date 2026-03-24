<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

final class CollectionSelectCachePlan
{
    /**
     * @param string[] $paramOrder
     * @param string[] $idColumns
     */
    public function __construct(
        public readonly string $relationId,
        public readonly string $statementId,
        public readonly string $resultMapId,
        public readonly array $paramOrder,
        public readonly array $idColumns,
        public readonly bool $identityEnabled,
    ) {}
}
