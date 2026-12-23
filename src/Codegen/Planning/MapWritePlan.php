<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\PrimaryKeyLookup;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Operations and snapshot fields of one result map. */
final readonly class MapWritePlan
{
    public UpdateFieldPlan $fields;

    public function __construct(
        public ResultMapIr $map,
        UpdateFieldPlan $fields,
        public RelationWritePlan $relations,
        public ?WriteOperationPlan $insert,
        public ?WriteOperationPlan $update,
        public ?WriteOperationPlan $delete,
        public ?PrimaryKeyLookup $refreshSource,
        /** Dispatch may skip the graph wrapper only when the operation has no cascades. */
        public ?string $fullUpdateMethod,
        public ?string $partialUpdateMethod,
    ) {
        $this->fields = $update?->singleRow === null ? $fields : $fields->forSingleRow($update->singleRow);
    }

    /** An owned batch may use a different client from the child's own statements. */
    public function refreshFor(?string $writer): ?PrimaryKeyLookup
    {
        return $this->refreshSource?->client === $writer ? $this->refreshSource : null;
    }
}
