<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final readonly class InsertOptionsIr
{
    /**
     * @param 'pg'|'mysql'|null $upsertDialect
     * @param list<string> $upsertConflictColumns
     * @param list<string> $upsertUpdateColumns
     */
    public function __construct(
        public ?SelectKeyIr $selectKey = null,
        public ?string $returning = null,
        public ?string $assignToParam = null,
        public ?string $upsertDialect = null,
        public array $upsertConflictColumns = [],
        public array $upsertUpdateColumns = [],
    ) {}

    /** Resolve the key receiver after the interface signature is available. */
    public function withSelectKey(SelectKeyIr $key): self
    {
        return new self(
            $key, $this->returning, $this->assignToParam,
            $this->upsertDialect, $this->upsertConflictColumns, $this->upsertUpdateColumns,
        );
    }
}
