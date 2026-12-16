<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\StatementIr;

final readonly class RelationSelect
{
    public bool $composite;

    /**
     * @param array<string, string> $columns
     * @param array<string, string> $argumentTypes
     */
    public function __construct(
        public int $id,
        public string $kind,
        public string $property,
        public ?string $parentAssignAccess,
        public StatementIr $select,
        public ?StatementIr $batchSelect,
        public string $prefix,
        public ?string $collectionClass,
        public ?string $backref,
        public ?string $backrefAssignAccess,
        public ?string $lazyClass,
        public array $columns,
        public array $argumentTypes,
        public ?int $batchChunk,
        public ?string $cacheId,
    ) {
        $this->composite = count($columns) > 1;
    }
}
