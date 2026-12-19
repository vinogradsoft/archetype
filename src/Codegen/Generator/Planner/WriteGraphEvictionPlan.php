<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal One cached relation affected by a graph write. */
final readonly class WriteGraphEvictionPlan
{
    /**
     * @param array<string, string> $currentProperties In collection parameter order.
     * @param array<string, list<string>>|null $snapshotFields Names that identify a previously read component.
     * @param array<string, string> $whereProperties Previous key properties by parameter.
     * @param array<string, list<string>> $maskFields Field mask names for each collection key component.
     */
    public function __construct(
        public string $relationId,
        public CrudSide $side,
        public WriteGraphEmissionPath $path,
        public array $currentProperties,
        public ?array $snapshotFields = null,
        public array $whereProperties = [],
        public ?LookupOldKeyPlan $lookup = null,
        public array $maskFields = [],
    ) {}
}
