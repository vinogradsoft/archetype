<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Ir\ResultMapIr;

final class RelationNode
{
    /**
     * @param string[] $columns
     * @param string[] $idColumns
     * @param RelationSelect[] $selectRelations
     * @param RelationNode[] $children
     */
    public function __construct(
        public readonly int $id,
        public readonly ?string $kind,
        public readonly ?string $property,
        public readonly ?string $collectionClass,
        public readonly ?string $backref,
        public readonly ?string $assignAccess,
        public readonly ResultMapIr $resultMap,
        public readonly string $prefix,
        public readonly string $builder,
        public readonly array $columns,
        public readonly array $idColumns,
        public readonly array $selectRelations,
        public readonly array $children,
        public readonly ?string $indexVar,
        public readonly ?string $bucketVar
    ) {}
}
