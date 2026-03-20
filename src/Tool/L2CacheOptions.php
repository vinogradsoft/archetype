<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class L2CacheOptions
{
    /**
     * @param list<string> $mappers
     * @param list<string> $evictEntityRegions
     * @param list<string> $evictCollectionRegions
     * @param list<string> $evictQueryRegions
     */
    public function __construct(
        public readonly string $bootstrapPath,
        public readonly string $bootstrapPolicy = 'repo',
        public readonly array $mappers = [],
        public readonly bool $list = false,
        public readonly bool $evictAll = false,
        public readonly array $evictEntityRegions = [],
        public readonly array $evictCollectionRegions = [],
        public readonly array $evictQueryRegions = [],
    ) {}
}
