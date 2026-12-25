<?php
declare(strict_types=1);

namespace Archetype\Cache;

/** @internal */
final class ArrayQueryCache implements QueryRevisions
{
    /** @var array<string, ArrayRegion> */
    private array $regions = [];
    /** @var array<array-key, string> */
    private array $revisions;

    public function __construct(private readonly ArrayCacheStore $store, private readonly string $namespace)
    {
        $name = RegionKeySpace::requireNamespace($namespace);
        $store->queryRevisions[$name] ??= [];
        $this->revisions = &$store->queryRevisions[$name];
    }

    public function region(string $name): ArrayRegion
    {
        return $this->regions[$name] ??= new ArrayRegion($this->store, $name, 'query', $this->namespace);
    }

    #[\Override]
    public function current(string $region): string
    {
        if (isset($this->revisions[$region])) {
            return $this->revisions[$region];
        }
        return $this->revisions[RegionKeySpace::requireName($region)] ??= $this->store->newQueryRevision();
    }

    #[\Override]
    public function beginInvalidation(string $region): \Closure
    {
        $region = RegionKeySpace::requireName($region);
        return function (bool $committed) use ($region): void {
            if ($committed) {
                unset($this->revisions[$region]);
                // Array entries expire only when read. The worker may never request an old key again.
                $this->region($region)->evictAll();
            }
        };
    }
}
