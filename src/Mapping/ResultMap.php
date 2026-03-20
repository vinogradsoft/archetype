<?php
declare(strict_types=1);

namespace Archetype\Mapping;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class ResultMap
{
    public function __construct(
        public readonly string $id,
    ) {}
}
