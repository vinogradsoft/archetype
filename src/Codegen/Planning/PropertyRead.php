<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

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
        public bool $mayInvokeHook = false,
        /** A selected property map fixes the access policy even when the slot is dynamic. */
        public ?string $dynamicAccess = null,
    ) {}

    public function canInvokeApplication(): bool
    {
        return $this->mayInvokeHook || $this->kind === PropertyReadKind::Getter || $this->kind === PropertyReadKind::Dynamic
            || $this->field?->hasConversion() === true;
    }
}
