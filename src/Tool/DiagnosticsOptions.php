<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class DiagnosticsOptions
{
    /** @param list<string> $inputPaths */
    public function __construct(
        public readonly array $inputPaths,
        public readonly ?string $autoloadPath = null,
        public readonly ?string $interface = null,
        public readonly ?string $profile = null,
        public readonly ?string $fetchProfile = null,
        public readonly bool $noSql = false,
        public readonly bool $schema = false,
        public readonly bool $strict = false,
        public readonly string $autoloadPolicy = 'repo',
        public readonly ?string $dialect = null,
    ) {
    }
}
