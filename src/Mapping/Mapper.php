<?php
declare(strict_types=1);

namespace Archetype\Mapping;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Mapper
{
    public function __construct(
        public readonly string $namespace,
        public readonly string $client = 'default',
        public readonly ?string $xml = null,
    ) {}
}
