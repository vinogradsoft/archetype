<?php
declare(strict_types=1);

namespace Archetype\Cache;

interface Region
{
    public function getName(): string;

    public function get(string $key): mixed;

    public function put(string $key, mixed $value, int $lifetime): void;

    public function evict(string $key): void;

    public function evictAll(): void;
}
