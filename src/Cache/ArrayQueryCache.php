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
    /** @var array<array-key, int> */
    private array $pending;

    public function __construct(private readonly ArrayCacheStore $store, private readonly string $namespace)
    {
        $name = RegionKeySpace::requireNamespace($namespace);
        $store->queryRevisions[$name] ??= [];
        $this->revisions = &$store->queryRevisions[$name];
        $store->pendingQueryInvalidations[$name] ??= [];
        $this->pending = &$store->pendingQueryInvalidations[$name];
    }

    public function region(string $name): ArrayRegion
    {
        return $this->regions[$name] ??= new ArrayRegion($this->store, $name, 'query', $this->namespace);
    }

    #[\Override]
    public function current(string $region): ?string
    {
        if ($this->pending === [] && isset($this->revisions[$region])) {
            return $this->revisions[$region];
        }
        $region = RegionKeySpace::requireName($region);
        if (isset($this->pending[$region])) {
            return null;
        }
        return $this->revisions[$region] ??= $this->store->newQueryRevision();
    }

    #[\Override]
    public function beginInvalidation(string $region): \Closure
    {
        $region = RegionKeySpace::requireName($region);
        $this->pending[$region] = ($this->pending[$region] ?? 0) + 1;
        $reservation = new ArrayQueryInvalidation(function (bool $committed) use ($region): void {
            try {
                // A rollback must never restore a revision discarded by another writer.
                if ($committed) {
                    unset($this->revisions[$region]);
                    // Array entries expire only when read. The worker may never request an old key again.
                    $this->region($region)->evictAll();
                }
            } finally {
                if (--$this->pending[$region] === 0) {
                    unset($this->pending[$region]);
                }
            }
        });
        return $reservation->finish(...);
    }
}
