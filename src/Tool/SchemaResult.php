<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Schema\SchemaSqlGenerator;

/** @phpstan-import-type SqlDiff from SchemaSqlGenerator */
final class SchemaResult
{
    /**
     * @param array<string, mixed>|null $diff
     * @param SqlDiff|null $sqlDiff
     * @param array<string, mixed>|null $compatibility
     * @param array<string, mixed>|null $plan
     * @param array<string, mixed>|null $status
     * @param 'up'|'down' $direction
     */
    public function __construct(
        public readonly string $action,
        public readonly ?string $outPath = null,
        public readonly ?array $diff = null,
        public readonly ?array $sqlDiff = null,
        public readonly ?array $compatibility = null,
        public readonly ?array $plan = null,
        public readonly bool $json = false,
        public readonly bool $pretty = false,
        public readonly bool $showRollback = false,
        public readonly bool $applied = false,
        public readonly bool $dryRun = false,
        public readonly string $direction = 'up',
        public readonly int $executedStatements = 0,
        public readonly bool $skipped = false,
        /** @var array<string,mixed>|null */
        public readonly ?array $applyInfo = null,
        /** @var array<string,mixed>|null */
        public readonly ?array $planInfo = null,
        public readonly ?string $applyReportPath = null,
        /** @var array<string,mixed>|null */
        public readonly ?array $status = null,
    ) {
    }

    public function hasStatementFailures(): bool
    {
        return ($this->applyInfo['failedStatements'] ?? 0) > 0;
    }

    /** @return array{sqlDiff:SqlDiff,apply:array<string,mixed>} */
    public function applyReport(): array
    {
        if ($this->applyInfo === null || $this->sqlDiff === null) {
            throw new \LogicException('Only schema apply produces an apply report.');
        }
        return ['sqlDiff' => $this->sqlDiff, 'apply' => $this->applyInfo];
    }
}
