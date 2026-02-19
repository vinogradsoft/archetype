<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class DiagnosticsOptions
{
    public function __construct(
        public readonly string $inPath,
        public readonly ?string $autoloadPath = null,
        public readonly ?string $interface = null,
        public readonly ?string $profile = null,
        public readonly ?string $fetchProfile = null,
        public readonly bool $noSql = false,
        public readonly bool $schema = false,
        public readonly bool $strict = false,
        public readonly string $autoloadPolicy = 'repo',
    ) {
    }
}
