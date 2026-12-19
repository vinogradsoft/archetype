<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class CodegenOptions
{
    /** @param list<string> $inputPaths */
    public function __construct(
        public readonly array $inputPaths,
        public readonly ?string $outDir = null,
        public readonly ?string $autoloadPath = null,
        public readonly ?string $interface = null,
        public readonly ?string $profile = null,
        public readonly ?string $fetchProfile = null,
        public readonly bool $list = false,
        public readonly bool $dryRun = false,
        public readonly string $autoloadPolicy = 'repo',
        public readonly bool $managed = false,
        public readonly ?string $dialect = null,
    ) {
    }
}
