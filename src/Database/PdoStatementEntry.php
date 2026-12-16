<?php
declare(strict_types=1);

namespace Archetype\Database;

use PDOStatement;

/**
 * @internal A statement and its parameter layout, local to one PdoClient.
 * @phpstan-import-type DbBindValues from Client
 */
final class PdoStatementEntry
{
    /** @var list<int|string> Bound binary slots to clear before this cursor becomes idle. */
    public array $lobSlots = [];

    /**
     * @param array<string, list<string>> $bindings MySQL aliases for repeated names.
     * @param list<int|string>|int|string|null $keys Null for a statement prepared by validateSql().
     */
    public function __construct(
        public readonly PDOStatement $statement,
        public readonly ?string $cacheKey = null,
        public readonly array $bindings = [],
        public readonly array|int|string|null $keys = null,
    ) {}

    /**
     * @param list<int|string>|int|string|null $keys
     * @param DbBindValues|null $values
     */
    public function forChangedLayout(array|int|string|null $keys, ?array $values): ?self
    {
        // Validation binds nothing. A repeated-name plan checks all its slots during expansion.
        if ($values === null || $this->bindings !== []) {
            return $this;
        }

        // The first execution after validation establishes the layout without preparing again.
        if ($this->keys === null) {
            return new self($this->statement, $this->cacheKey, $this->bindings, $keys);
        }

        // PDO can retain an omitted binding. Only named parameters may change order.
        if (!is_array($this->keys) || count($this->keys) !== count($values)) {
            return null;
        }
        foreach ($this->keys as $key) {
            if (!is_string($key) || !array_key_exists($key, $values)) {
                return null;
            }
        }
        return $this;
    }
}
