<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class SeedOptions
{
    public function __construct(
        public readonly string $inputPath,
        public readonly ?string $db = null,
        public readonly ?string $schema = null,
        public readonly string $pattern = '*.sql',
        public readonly bool $truncate = false,
        public readonly bool $dryRun = false,
    ) {
    }
}
