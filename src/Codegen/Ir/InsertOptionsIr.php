<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final readonly class InsertOptionsIr
{
    /**
     * @param 'pg'|'mysql'|null $upsertDialect
     * @param list<string> $upsertConflictColumns
     * @param list<string> $upsertUpdateColumns
     * @param array<string, string> $policyValues Column => SQL expression in insertion order.
     */
    public function __construct(
        public ?SelectKeyIr $selectKey = null,
        public ?string $returning = null,
        public ?string $assignToParam = null,
        public ?string $upsertDialect = null,
        public array $upsertConflictColumns = [],
        public array $upsertUpdateColumns = [],
        public array $policyValues = [],
    ) {
        if ($returning !== null && $selectKey?->keyFromParam !== null) {
            throw new \InvalidArgumentException('returning cannot be combined with keyFromParam');
        }
        if ($returning !== null && $selectKey !== null && $selectKey->sql !== '') {
            throw new \InvalidArgumentException('returning cannot be combined with selectKey SQL');
        }
        if ($returning === '*' && $selectKey !== null) {
            throw new \InvalidArgumentException('returning "*" cannot be combined with keyProperty');
        }
        if ($upsertDialect !== null && $selectKey !== null) {
            throw new \InvalidArgumentException('upsert is not compatible with selectKey/keyProperty/keyFromParam');
        }
        if ($upsertDialect !== null && $upsertConflictColumns === []) {
            throw new \InvalidArgumentException('upsertConflict requires at least one column');
        }
        if ($upsertDialect === null && ($upsertConflictColumns !== [] || $upsertUpdateColumns !== [])) {
            throw new \InvalidArgumentException('upsertConflict/upsertUpdate require upsert');
        }
    }

    /** Resolve the key receiver after the interface signature is available. */
    public function withSelectKey(SelectKeyIr $key): self
    {
        return new self(
            $key, $this->returning, $this->assignToParam,
            $this->upsertDialect, $this->upsertConflictColumns, $this->upsertUpdateColumns, $this->policyValues,
        );
    }
}
