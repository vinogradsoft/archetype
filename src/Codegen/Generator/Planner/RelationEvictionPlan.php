<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\ResultMapIr;

/** @internal A link, unlink or other single-item relation write. */
final readonly class RelationEvictionPlan
{
    /** @param string[] $order */
    public function __construct(
        public string $relationId,
        public ResultMapIr $map,
        public array $order,
        public RelationMutationEmissionPath $path,
        public StatementKeyPlan $arguments,
        public ?LookupOldKeyPlan $lookup = null,
    ) {}
}
