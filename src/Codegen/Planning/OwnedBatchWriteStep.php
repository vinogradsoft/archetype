<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\RelationMapIr;

/** @internal One statement per chunk. Only a merge has a known set of assigned fields. */
final readonly class OwnedBatchWriteStep
{
    /** @param non-empty-array<string, true>|null $mask */
    public function __construct(
        public RelationMapIr $relation,
        public RelationWriteTarget $target,
        public OwnedAction $action,
        public string $statementId,
        public string $method,
        public int $chunkSize,
        public bool $checkDuplicateIds,
        public SnapshotAction $snapshot,
        public ?array $mask,
    ) {}
}
