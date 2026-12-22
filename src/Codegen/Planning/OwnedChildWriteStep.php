<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\RelationMapIr;

/** @internal Invoke the resolved graph method for each child, including discriminator dispatch. */
final readonly class OwnedChildWriteStep
{
    public function __construct(
        public RelationMapIr $relation,
        public RelationWriteTarget $target,
        public string $method,
    ) {}
}
