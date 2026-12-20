<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\RelationQuery;

/** @internal A use of a secondary read under a particular join prefix. */
final readonly class RelationSelect
{
    public function __construct(
        public int $id,
        public string $prefix,
        public RelationQuery $query,
        public ?LazyRelationPlan $lazy,
        public PropertyAssignment $assignment,
        public ?PropertyAssignment $backref,
    ) {}
}
