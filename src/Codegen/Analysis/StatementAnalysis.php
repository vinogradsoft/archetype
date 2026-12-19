<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

/**
 * @internal Facts about writes, independent of the PHP property and cache configuration.
 * Column keys are uppercase. Parameter names retain their original case and property paths.
 */
final readonly class StatementAnalysis
{
    /**
     * @param array<string, true>|null $assignments Null if assignment targets cannot be proven.
     * @param array<string, list<string>> $predicates Values constraining a column on every execution path.
     * @param list<string> $parameters
     * @param array<string, array<string, true>>|null $fieldColumns Assignment targets by mask field.
     */
    public function __construct(
        public ?array $assignments,
        public array $predicates,
        public array $parameters,
        public ?int $setOffset = null,
        public ?int $whereOffset = null,
        public ?array $fieldColumns = null,
    ) {}

    /**
     * @param string[] $columns
     * @return bool|null Null means the SQL cannot establish stability.
     */
    public function writesAny(array $columns): ?bool
    {
        if ($this->assignments === null || $columns === []) {
            return null;
        }
        foreach ($columns as $column) {
            if (isset($this->assignments[strtoupper($column)])) {
                return true;
            }
        }
        return false;
    }
}
