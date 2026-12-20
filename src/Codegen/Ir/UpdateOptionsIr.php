<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

/** @internal */
final readonly class UpdateOptionsIr
{
    /** @param list<string> $auditAssignments */
    public function __construct(
        public bool $optimisticLock = false,
        public ?string $versionProperty = null,
        public array $auditAssignments = [],
    ) {
        if ($versionProperty !== null && !$optimisticLock) {
            throw new \InvalidArgumentException('versionProperty requires optimisticLock="true"');
        }
    }
}
