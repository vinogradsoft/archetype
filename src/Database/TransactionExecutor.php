<?php
declare(strict_types=1);

namespace Archetype\Database;

interface TransactionExecutor
{
    public function beginTransaction(): bool;

    public function commit(): bool;

    public function rollBack(): bool;

    public function getName(): string;

    public function getLevel(): int;

    /**
     * Return the current scope ID or the ID at a one-based depth.
     * A missing level, including an empty stack, has no ID.
     * Each successful begin gets a fresh ID, including when a depth is reused.
     */
    public function getScopeId(?int $level = null): ?int;
}
