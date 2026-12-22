<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\RelationMapIr;

/** @internal A null property passes the object itself. */
final readonly class RelationWriteStep
{
    /** @param array<string, array{child:bool, property:?string}> $arguments Parameters in signature order. */
    public function __construct(
        public RelationMapIr $relation,
        public ?RelationWriteTarget $target,
        public string $statementId,
        public string $method,
        public array $arguments,
        public bool $needsChild,
        public SnapshotAction $snapshot,
    ) {}
}
