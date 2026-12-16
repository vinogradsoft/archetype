<?php
declare(strict_types=1);

namespace Archetype\Mapping;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class Select
{
    public function __construct(
        public readonly string $sql,
        public readonly ?string $resultType = null,
        public readonly ?string $client = null,
        public readonly ?string $lookup = null,
    ) {}
}
