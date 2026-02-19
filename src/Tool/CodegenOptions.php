<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class CodegenOptions
{
    public function __construct(
        public readonly string $inPath,
        public readonly ?string $outDir = null,
        public readonly ?string $autoloadPath = null,
        public readonly ?string $interface = null,
        public readonly ?string $profile = null,
        public readonly ?string $fetchProfile = null,
        public readonly bool $list = false,
        public readonly bool $dryRun = false,
        public readonly string $autoloadPolicy = 'repo',
    ) {
    }
}
