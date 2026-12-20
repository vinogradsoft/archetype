<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Access to mapped object state. Parameter bindings have their own conversion rules. */
final readonly class HydratedProperty
{
    public function __construct(
        public ?string $getter,
        public bool $directRead,
        public ?string $setter,
        public bool $privateParent,
        public ?string $readonlyOwner,
        public bool $checkIdentity,
        public bool $preserveIdentity,
    ) {}
}
