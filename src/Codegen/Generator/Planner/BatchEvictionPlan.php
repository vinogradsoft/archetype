<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Read keys from each batch item, optionally fetching the previous values. */
final readonly class BatchEvictionPlan
{
    /** @param string[] $order */
    public function __construct(
        public string $relationId,
        public ResultMapIr $map,
        public array $order,
        public string $batchParam,
        public string $mutationType,
        public BatchEmissionPath $path,
        public ?CurrentKeyPlan $current,
        public ?LookupOldKeyPlan $lookup,
    ) {}
}
