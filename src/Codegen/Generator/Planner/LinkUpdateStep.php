<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal A prepared input is reused after the original links have been removed. */
final readonly class LinkUpdateStep
{
    public function __construct(
        public LinkAction $action,
        public RelationWriteStep $operation,
        public int $position,
        public bool $prepared = false,
    ) {}
}
