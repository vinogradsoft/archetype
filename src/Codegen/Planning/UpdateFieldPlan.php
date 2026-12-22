<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal */
final readonly class UpdateFieldPlan
{
    /**
     * @param array<string, string> $properties Snapshot key to mapped property path.
     * @param array<string, array<string, true>> $masks Conditional SET keys per statement ID.
     * @param array<string, true> $allowlist Fields that may trigger a write.
     * @param array<string, true> $required Top-level properties needed by a full update.
     */
    public function __construct(
        public array $properties,
        public array $masks,
        public array $allowlist,
        public array $required,
        public ?string $optimisticVersion,
        public ?string $fullOnlyStatement,
    ) {}

    /** A shared snapshot can be wider than this mapper's proven SET list. */
    public function forSingleRow(SingleRowUpdatePlan $update): self
    {
        $written = array_intersect_key($this->allowlist, $update->fields);
        if ($written === $this->allowlist && $written === $this->required) {
            return $this;
        }
        return new self(
            $this->properties, $this->masks, $written, $written, $this->optimisticVersion, $this->fullOnlyStatement,
        );
    }
}
