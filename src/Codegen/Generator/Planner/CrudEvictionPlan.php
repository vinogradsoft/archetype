<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\ResultMapIr;

/** @internal One direct write. Recovery arguments come from WHERE or feed the selected lookup. */
final readonly class CrudEvictionPlan
{
    /**
     * @param string[] $order
     * @param array<string, list<string>>|null $snapshotFields
     */
    public function __construct(
        public string $relationId,
        public ResultMapIr $map,
        public array $order,
        public CrudEmissionPlan $emission,
        public ?StatementKeyPlan $current,
        public ?StatementKeyPlan $identity,
        public ?array $snapshotFields,
        public ?StatementKeyPlan $recovery,
        public ?LookupOldKeyPlan $lookup,
        public SnapshotAction $snapshot,
    ) {}
}
