<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal Operations and snapshot fields of one result map. */
final readonly class MapWritePlan
{
    public function __construct(
        public UpdateFieldPlan $fields,
        public RelationWritePlan $relations,
        public ?WriteOperationPlan $insert,
        public ?WriteOperationPlan $update,
        public ?WriteOperationPlan $delete,
        public ?EntityCacheRefreshPlan $refresh,
    ) {}
}
