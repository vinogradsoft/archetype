<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal A use of a secondary read under a particular join prefix. */
final readonly class RelationSelect
{
    public function __construct(
        public int $id,
        public string $prefix,
        public DirectSelectPlan|BatchSelectPlan|LazyRelationPlan $load,
        public PropertyAssignment $assignment,
        public ?string $ownerType,
    ) {}
}
