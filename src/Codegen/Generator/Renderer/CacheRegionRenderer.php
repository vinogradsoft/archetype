<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

/**
 * The two namespaces have the same region lifecycle. Emit direct calls with
 * concrete names so a mapper never dispatches on the region kind at runtime.
 */
enum CacheRegionRenderer
{
    case Entity;
    case Collection;

    private function index(): string
    {
        return $this === self::Entity ? '$type' : '$relationId';
    }

    public function property(): string
    {
        return <<<PHP
    /** @var array<string, \\Archetype\\Cache\\RegionPersister> */
    private array \$l2{$this->name}Persisters = [];
PHP;
    }

    public function persister(): string
    {
        $id = $this->index();
        $constant = 'L2_' . strtoupper($this->name) . '_CACHE_CONFIG';
        return <<<PHP
    private function l2{$this->name}CachePersister(string {$id}): ?\\Archetype\\Cache\\RegionPersister
    {
        if (\$this->l2CacheFactory === null) {
            return null;
        }
        if (isset(\$this->l2{$this->name}Persisters[{$id}])) {
            return \$this->l2{$this->name}Persisters[{$id}];
        }
        \$config = self::{$constant}[{$id}] ?? null;
        if (\$config === null) {
            return null;
        }

        try {
            \$region = \$this->l2CacheFactory->get{$this->name}Region(\$config['region']);
        } catch (\\Throwable) {
            return null;
        }
        // Keep invalid usage or a missing lock contract visible to the caller.
        return \$this->l2{$this->name}Persisters[{$id}] = new \\Archetype\\Cache\\RegionPersister(
            \$region, \$config['usage'], \$this->l2CacheLogger,
        );
    }
PHP;
    }

    public function eviction(): string
    {
        $id = $this->index();
        $suffix = $this === self::Entity ? 'Type' : 'Relation';
        $fallback = $this === self::Entity ? '' : <<<'PHP'
        if ($key === \Archetype\Cache\CollectionCacheKey::EVICT_REGION) {
            $this->l2CollectionCacheEvictRelationRegion($relationId);
            return;
        }

PHP;
        $constant = 'L2_' . strtoupper($this->name) . '_CACHE_CONFIG';
        return <<<PHP
    private function l2{$this->name}CacheEvict(string {$id}, ?string \$key): void
    {
        if (\$key === null) {
            return;
        }
{$fallback}        \$persister = \$this->l2{$this->name}CachePersister({$id});
        try {
            \$persister?->evict(\$key);
        } catch (\\Throwable) {
            // Cache backend failure must not break the write.
        }
    }

    private function l2{$this->name}CacheEvict{$suffix}Region(string {$id}): void
    {
        \$persister = \$this->l2{$this->name}CachePersister({$id});
        try {
            \$persister?->evictRegion();
        } catch (\\Throwable) {
            // Eviction is best effort.
        }
    }

    private function l2{$this->name}CacheEvictAllRegions(): void
    {
        \$evicted = [];
        foreach (self::{$constant} as {$id} => \$_) {
            \$persister = \$this->l2{$this->name}CachePersister({$id});
            if (\$persister === null) {
                continue;
            }
            try {
                \$region = \$persister->getRegionName();
                if (\$region !== '' && !isset(\$evicted[\$region])) {
                    \$evicted[\$region] = true;
                    \$persister->evictRegion();
                }
            } catch (\\Throwable) {
                // Continue with the remaining regions.
            }
        }
    }
PHP;
    }

    public static function load(): string
    {
        return <<<'PHP'
        try {
            $entry = $persister->load($key);
        } catch (\Throwable) {
            return null;
        }
PHP;
    }

    public static function discardInvalidEntry(): string
    {
        return <<<'PHP'
        if ($entry !== null) {
            try {
                $persister->evict($key);
            } catch (\Throwable) {
                // The data access class will reload the row.
            }
        }
PHP;
    }

    public static function store(string $entry): string
    {
        return <<<PHP
        try {
            \$lifetime = \$this->l2CacheFactory->getRegionsConfiguration()->getLifetime(\$persister->getRegionName());
        } catch (\\Throwable) {
            \$lifetime = 0;
        }
        try {
            \$persister->store(\$key, {$entry}, \$lifetime);
        } catch (\\Throwable) {
            // Cache backend failure must not break reads or writes.
        }
PHP;
    }
}
