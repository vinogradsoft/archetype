<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\ResultMapIr;

final readonly class RelationNode
{
    /**
     * @param string[] $columns
     * @param string[] $idColumns
     * @param RelationSelect[] $selectRelations
     * @param RelationNode[] $children
     */
    public function __construct(
        public int $id,
        public ?string $kind,
        public ?string $property,
        public ?string $collectionClass,
        public ?string $backref,
        public ?string $assignAccess,
        public ResultMapIr $resultMap,
        public string $prefix,
        public array $columns,
        public array $idColumns,
        public array $selectRelations,
        public array $children,
    ) {}
}
