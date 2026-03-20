<?php
declare(strict_types=1);

namespace Archetype\Mapper;

final class SharedIdentityMap
{
    /** @var array<string, object> */
    private array $map = [];

    public function get(string $type, ?string $key): ?object
    {
        if ($key === null) {
            return null;
        }
        $id = $type . ':' . $key;
        return $this->map[$id] ?? null;
    }

    public function put(string $type, ?string $key, object $entity): void
    {
        if ($key === null) {
            return;
        }
        $id = $type . ':' . $key;
        $this->map[$id] = $entity;
    }

    public function remove(string $type, ?string $key): void
    {
        if ($key === null) {
            return;
        }
        $id = $type . ':' . $key;
        unset($this->map[$id]);
    }

    /** @return array<string, object> */
    public function getAll(): array
    {
        return $this->map;
    }

    public function clear(): void
    {
        $this->map = [];
    }
}
