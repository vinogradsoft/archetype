<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal One cached relation affected by a graph write. */
final readonly class WriteGraphEvictionPlan
{
    /**
     * @param array<string, array{property:string, column:string}> $key In collection parameter order.
     * @param array<string, string> $whereProperties Previous key properties by parameter.
     * @param string[] $guardFields Fields that would change a key without a recoverable previous value.
     */
    public function __construct(
        public string $relationId,
        public CrudSide $side,
        public WriteGraphEmissionPath $path,
        public array $key,
        public array $whereProperties = [],
        public ?LookupOldKeyPlan $lookup = null,
        public array $guardFields = [],
    ) {}
}
