<?php
declare(strict_types=1);

namespace Archetype\Mapping;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class Insert
{
    public function __construct(
        public readonly string $sql,
        public readonly ?string $client = null,
    ) {}
}
