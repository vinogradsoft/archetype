<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

/**
 * @internal Facts about writes, independent of the PHP property and cache configuration.
 * Column keys are uppercase. An assignment maps a column to the original parameter path
 * or false for an expression or conflicting sources. Neither establishes a new owner.
 */
final readonly class StatementAnalysis
{
    /**
     * @param array<string, string|false>|null $assignments Null if assignment targets cannot be proven.
     * @param array<string, list<string>> $predicates Values constraining a column on every execution path.
     * @param list<string> $parameters
     * @param array<string,string|false> $assignmentGuards Conditional column to its fields.* key,
     *        or false when a different SQL branch controls the assignment.
     */
    public function __construct(
        public ?array $assignments,
        public array $predicates,
        public array $parameters,
        public ?int $setOffset = null,
        public ?int $whereOffset = null,
        public array $assignmentGuards = [],
        public ?string $table = null,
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
