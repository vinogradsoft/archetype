<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\PropertyMapFieldIr;

/** @internal Explicit converters apply only after a successful read. */
final readonly class PropertyRead
{
    public function __construct(
        public string $property,
        public PropertyReadKind $kind,
        public ?string $method = null,
        public ?string $mapId = null,
        public ?PropertyMapFieldIr $field = null,
    ) {}
}
