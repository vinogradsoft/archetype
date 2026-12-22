<?php
declare(strict_types=1);

namespace Test\Integration\Support;

use Archetype\Cache\ConcurrentRegion;
use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\Lock;
use Archetype\Cache\Region;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\QueryRevisions;

class L2FailureRegion implements Region
{
    /** @var array<string, mixed> */
    protected array $items = [];

    /** @var array<string, true> */
    protected array $failOn = [];

    public int $getCalls = 0;
    public int $putCalls = 0;
    public int $evictCalls = 0;
    public int $evictAllCalls = 0;

    public function __construct(
        private readonly string $name
    ) {
    }

    public function setFail(string $operation, bool $enabled = true): void
    {
        if ($enabled) {
            $this->failOn[$operation] = true;
            return;
        }

        unset($this->failOn[$operation]);
    }

    protected function shouldFail(string $operation): bool
    {
        return isset($this->failOn[$operation]);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->items);
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function items(): array
    {
        return $this->items;
    }

    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    #[\Override]
    public function get(string $key): mixed
    {
        $this->getCalls++;
        if ($this->shouldFail('get')) {
            throw new \RuntimeException('cache get failed');
        }

        return $this->items[$key] ?? null;
    }

    #[\Override]
    public function put(string $key, mixed $value, int $lifetime): void
    {
        $this->putCalls++;
        if ($this->shouldFail('put')) {
            throw new \RuntimeException('cache put failed');
        }

        $this->items[$key] = $value;
    }

    #[\Override]
    public function evict(string $key): void
    {
        $this->evictCalls++;
        if ($this->shouldFail('evict')) {
            throw new \RuntimeException('cache evict failed');
        }

        unset($this->items[$key]);
    }

    #[\Override]
    public function evictAll(): void
    {
        $this->evictAllCalls++;
        if ($this->shouldFail('evictAll')) {
            throw new \RuntimeException('cache evictAll failed');
        }

        $this->items = [];
    }
}

final class L2FailureConcurrentRegion extends L2FailureRegion implements ConcurrentRegion
{
    #[\Override]
    public function lock(string $key): Lock
    {
        return new Lock('lock:' . $key, 0);
    }

    #[\Override]
    public function unlock(string $key, Lock $lock): void
    {
    }
}

final class L2FailureQueryRevisions implements QueryRevisions
{
    public int $reads = 0;
    public bool $failRead = false;
    public bool $failUpdate = false;
    private array $stamps = [];

    #[\Override]
    public function current(string $region): string
    {
        $this->reads++;
        if ($this->failRead) {
            throw new \RuntimeException('revision read failed');
        }

        return (string)($this->stamps[$region] ??= 1);
    }

    #[\Override]
    public function beginInvalidation(string $region): \Closure
    {
        return function (bool $committed) use ($region): void {
            if (!$committed) {
                return;
            }
            if ($this->failUpdate) {
                throw new \RuntimeException('revision update failed');
            }
            $this->stamps[$region] = ($this->stamps[$region] ?? 0) + 1;
        };
    }
}

final class L2FailureFactory implements L2CacheFactory
{
    /** @param array<string, Region> $entityRegions */
    /** @param array<string, Region> $collectionRegions */
    /** @param array<string, Region> $queryRegions */
    public function __construct(
        private readonly RegionsConfiguration $configuration,
        private array $entityRegions = [],
        private array $collectionRegions = [],
        private array $queryRegions = [],
        private readonly QueryRevisions $revisions = new L2FailureQueryRevisions()
    ) {
    }

    #[\Override]
    public function getRegionsConfiguration(): RegionsConfiguration
    {
        return $this->configuration;
    }

    #[\Override]
    public function getEntityRegion(string $regionName): Region
    {
        return $this->resolveRegion($this->entityRegions, $regionName);
    }

    #[\Override]
    public function getCollectionRegion(string $regionName): Region
    {
        return $this->resolveRegion($this->collectionRegions, $regionName);
    }

    #[\Override]
    public function getQueryRegion(string $regionName): Region
    {
        return $this->resolveRegion($this->queryRegions, $regionName);
    }

    #[\Override]
    public function getQueryRevisions(): QueryRevisions
    {
        return $this->revisions;
    }

    /**
     * @param array<string, Region> $regions
     */
    private function resolveRegion(array &$regions, string $regionName): Region
    {
        return $regions[$regionName] ??= new L2FailureRegion($regionName);
    }
}
