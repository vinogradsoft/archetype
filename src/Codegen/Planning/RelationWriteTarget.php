<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ResultMapIr;

/** @internal The declared child map, its accepted concrete types and an optional lazy association. */
final readonly class RelationWriteTarget
{
    /** @param non-empty-list<string> $types */
    public function __construct(
        public ResultMapIr $map,
        public array $types,
        public ?string $lazyKey,
    ) {}
}
