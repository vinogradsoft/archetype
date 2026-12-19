<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class CodegenResult
{
    /**
     * @param list<string> $generatedPaths
     * @param list<string> $listedPaths
     * @param array<string,string>|null $changes Output path => create, update, keep or remove in managed mode.
     */
    public function __construct(
        public readonly int $totalFiles,
        public readonly string $outDir,
        public readonly bool $dryRun,
        public readonly array $generatedPaths,
        public readonly array $listedPaths,
        public readonly ?array $changes = null,
    ) {
    }
}
