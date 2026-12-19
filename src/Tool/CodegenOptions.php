<?php
declare(strict_types=1);

namespace Archetype\Tool;

final readonly class CodegenOptions extends MappingOptions
{
    /** @param list<string> $inputPaths */
    public function __construct(
        array $inputPaths,
        public ?string $outDir = null,
        ?string $autoloadPath = null,
        ?string $interface = null,
        ?string $profile = null,
        ?string $fetchProfile = null,
        public bool $list = false,
        public bool $dryRun = false,
        string $autoloadPolicy = 'repo',
        public bool $managed = false,
        ?string $dialect = null,
    ) {
        parent::__construct($inputPaths, $autoloadPath, $interface, $profile, $fetchProfile, $autoloadPolicy, $dialect);
    }
}
