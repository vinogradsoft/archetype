<?php
declare(strict_types=1);

namespace Archetype\Mapper;

final class SharedSnapshotMap
{
    /** @var array<string, array> */
    private array $map = [];

    public function get(string $type, ?string $key): ?array
    {
        if ($key === null) {
            return null;
        }
        $id = $type . ':' . $key;
        return $this->map[$id] ?? null;
    }

    public function put(string $type, ?string $key, array $snapshot): void
    {
        if ($key === null) {
            return;
        }
        $id = $type . ':' . $key;
        $this->map[$id] = $snapshot;
    }

    public function remove(string $type, ?string $key): void
    {
        if ($key === null) {
            return;
        }
        $id = $type . ':' . $key;
        unset($this->map[$id]);
    }

    public function clear(): void
    {
        $this->map = [];
    }
}
