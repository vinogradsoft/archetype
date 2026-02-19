<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class CodegenResult
{
    /**
     * @param list<string> $generatedPaths
     * @param list<string> $listedPaths
     */
    public function __construct(
        public readonly int $totalFiles,
        public readonly string $outDir,
        public readonly bool $dryRun,
        public readonly array $generatedPaths,
        public readonly array $listedPaths,
    ) {
    }
}
