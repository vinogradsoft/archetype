<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Reading a stream and buffering a joined graph use different identity lifetimes. */
final readonly class StatementReadPlan
{
    public bool $cursor;
    public bool $rowTransaction;

    /**
     * @param array<string, string> $lookup Parameters in primary key order.
     * @param array{criteria?:string, projection?:string, pagination?:string} $modifiers Method arguments by role.
     */
    public function __construct(
        public ?ResultMapIr $map,
        public ?RelationPlan $relations,
        public bool $stream,
        public bool $collection,
        public bool $shareRows,
        public bool $tracksIdentity,
        public bool $locked,
        public array $lookup,
        public array $modifiers,
        public bool $pageWithCriteria,
    ) {
        $this->cursor = $relations?->usesCursor() ?? false;
        $this->rowTransaction = $relations === null && $tracksIdentity;
    }
}
