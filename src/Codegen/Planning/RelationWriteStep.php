<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal A null property passes the object itself. */
final readonly class RelationWriteStep
{
    /** @param array<string, array{child:bool, property:?string}> $arguments Parameters in signature order. */
    public function __construct(
        public RelationMapIr $relation,
        public ?ResultMapIr $target,
        public string $statementId,
        public string $method,
        public array $arguments,
        public bool $needsChild,
    ) {}
}
