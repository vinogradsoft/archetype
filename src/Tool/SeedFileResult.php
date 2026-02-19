<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class SeedFileResult
{
    public function __construct(
        public readonly string $path,
        public readonly int $statements,
    ) {
    }
}
