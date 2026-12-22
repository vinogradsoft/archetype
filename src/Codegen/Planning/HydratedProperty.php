<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ScalarType;

/** @internal Inline cast, assignment and identity checks for a single hydrated property. */
final readonly class HydratedProperty
{
    public function __construct(
        public ?string $setter,
        public bool $privateParent,
        public ?string $readonlyOwner,
        public bool $checkIdentity,
        public bool $preserveIdentity,
        public ?ScalarType $scalarCast,
    ) {}
}
