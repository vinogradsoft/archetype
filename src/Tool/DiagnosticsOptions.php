<?php
declare(strict_types=1);

namespace Archetype\Tool;

final readonly class DiagnosticsOptions extends MappingOptions
{
    /** @param list<string> $inputPaths */
    public function __construct(
        array $inputPaths,
        ?string $autoloadPath = null,
        ?string $interface = null,
        ?string $profile = null,
        ?string $fetchProfile = null,
        public bool $noSql = false,
        public bool $schema = false,
        public bool $strict = false,
        string $autoloadPolicy = 'repo',
        ?string $dialect = null,
    ) {
        parent::__construct($inputPaths, $autoloadPath, $interface, $profile, $fetchProfile, $autoloadPolicy, $dialect);
    }
}
