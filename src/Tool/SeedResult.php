<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class SeedResult
{
    /**
     * @param list<string> $files
     * @param list<SeedFileResult> $appliedFiles
     */
    public function __construct(
        public readonly bool $dryRun,
        public readonly array $files,
        public readonly array $appliedFiles,
        public readonly int $totalStatements,
    ) {
    }
}
