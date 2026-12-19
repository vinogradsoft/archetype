<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

final class CrudResolutionAvailability
{
    public function __construct(
        public readonly bool $currentResolved,
        public readonly bool $snapshotOldResolved,
        public readonly bool $whereOldResolved,
        public readonly bool $lookupOldResolved,
    ) {}
}
