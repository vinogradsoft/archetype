<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

/** @internal An empty update list preserves stored values, including MySQL's self-assignment. */
final readonly class UpsertIr
{
    /** @var non-empty-list<string> */
    public array $conflictColumns;
    /** Only ON CONFLICT restricts the server's choice of unique index. */
    public bool $explicitTarget;
    /** MySQL executes an UPDATE even when it copies no values from the proposed row. */
    public bool $writesOnConflict;

    /**
     * @param 'pg'|'mysql' $dialect
     * @param list<string> $conflictColumns
     * @param list<string> $updateColumns Columns copied from the proposed row on conflict.
     */
    public function __construct(
        public string $dialect,
        array $conflictColumns,
        public array $updateColumns = [],
    ) {
        if ($conflictColumns === []) {
            throw new \InvalidArgumentException('upsertConflict requires at least one column');
        }
        $this->conflictColumns = $conflictColumns;
        $this->explicitTarget = $dialect === 'pg';
        $this->writesOnConflict = !$this->explicitTarget || $updateColumns !== [];
    }

    /** A changed row must have the proposed key both before and after a conflict. */
    public function confinesWriteTo(string $column): bool
    {
        return !$this->writesOnConflict
            || ($this->explicitTarget && self::contains($this->conflictColumns, $column) && !$this->updates($column));
    }

    public function updates(string $column): bool
    {
        return self::contains($this->updateColumns, $column);
    }

    /** @param list<string> $columns Unquoted directive identifiers. */
    private static function contains(array $columns, string $column): bool
    {
        return array_any($columns, static fn(string $name): bool => strcasecmp($name, $column) === 0);
    }
}
