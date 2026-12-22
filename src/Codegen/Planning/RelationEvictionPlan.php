<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ResultMapIr;

/** @internal A link, unlink or other single-item relation write. */
final readonly class RelationEvictionPlan
{
    public ?LookupOldKeyPlan $lookup;

    /** @param string[] $order */
    public function __construct(
        public string $relationId,
        public ResultMapIr $map,
        public array $order,
        public RelationMutationEmissionPath $path,
        public StatementKeyPlan $arguments,
    ) {
        $this->lookup = $arguments->lookup;
    }
}
