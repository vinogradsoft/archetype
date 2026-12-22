<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class RegionsConfiguration
{
    /** @var array<array-key, int> */
    private array $lifetimes;

    /**
     * @param array<array-key, int> $lifetimes PHP stores decimal string keys as integers.
     */
    public function __construct(
        private readonly int $defaultLifetime = 0,
        array $lifetimes = []
    ) {
        if ($this->defaultLifetime < 0) {
            throw new \RuntimeException('Default region lifetime must be >= 0.');
        }

        $normalized = [];
        foreach ($lifetimes as $regionName => $lifetime) {
            $name = RegionKeySpace::requireName((string)$regionName);
            if ($lifetime < 0) {
                throw new \RuntimeException("Region lifetime for '{$name}' must be >= 0.");
            }
            $normalized[$name] = $lifetime;
        }
        $this->lifetimes = $normalized;
    }

    public function getDefaultLifetime(): int
    {
        return $this->defaultLifetime;
    }

    public function getLifetime(string $regionName): int
    {
        $name = RegionKeySpace::requireName($regionName);
        return $this->lifetimes[$name] ?? $this->defaultLifetime;
    }

    public function hasLifetime(string $regionName): bool
    {
        $name = RegionKeySpace::requireName($regionName);
        return array_key_exists($name, $this->lifetimes);
    }

    public function withDefaultLifetime(int $lifetime): self
    {
        if ($lifetime < 0) {
            throw new \RuntimeException('Default region lifetime must be >= 0.');
        }
        return new self($lifetime, $this->lifetimes);
    }

    public function withRegionLifetime(string $regionName, int $lifetime): self
    {
        if ($lifetime < 0) {
            throw new \RuntimeException('Region lifetime must be >= 0.');
        }
        $name = RegionKeySpace::requireName($regionName);
        $lifetimes = $this->lifetimes;
        $lifetimes[$name] = $lifetime;
        return new self($this->defaultLifetime, $lifetimes);
    }

    public function withoutRegionLifetime(string $regionName): self
    {
        $name = RegionKeySpace::requireName($regionName);
        $lifetimes = $this->lifetimes;
        unset($lifetimes[$name]);
        return new self($this->defaultLifetime, $lifetimes);
    }

    /**
     * @return array<array-key, int>
     */
    public function all(): array
    {
        return $this->lifetimes;
    }
}
