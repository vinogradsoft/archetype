<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal A null setter writes the property in its declaring scope. */
final readonly class PropertyAssignment
{
    public function __construct(
        public string $property,
        public ?string $setter,
        public bool $byReference = false,
    ) {}
}
