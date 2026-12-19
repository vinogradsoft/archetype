<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\Planner\MapperCachePlan;

/** The L2CacheApi surface is fixed. Disabled operations have no runtime dependencies. */
final readonly class CacheApiRenderer
{
    public function __construct(private GeneratorContext $context) {}

    public function render(MapperCachePlan $cache): string
    {
        $parts = [];
        if ($cache->entities !== []) {
            $parts[] = $this->entityKeys();
        }
        if ($cache->collectionRegions !== []) {
            $parts[] = $this->collectionKeys();
        }
        $parts[] = $this->queries($cache->needsQueryCache());
        $parts[] = $this->entities($cache->entityRegions);
        $parts[] = $this->collections($cache->collectionRegions);
        $parts[] = $this->evictAll($cache);
        return implode("\n\n", $parts);
    }

    private function queries(bool $enabled): string
    {
        return $this->method('queryCacheRegions(): array', [
            $enabled ? 'return $this->dataAccess->queryCache()->regions;' : 'return [];',
        ], '@return list<string>') . "\n\n" . $this->method(
            'evictQueryRegions(?array $regions = null): void',
            $enabled ? ['$this->dataAccess->queryCache()->invalidate(regions: $regions);'] : [],
            '@param list<string>|null $regions',
        );
    }

    /** @param list<string> $regions */
    private function entities(array $regions): string
    {
        $normalize = [
            '$type = ltrim($type, \'\\\\\');',
            '$key = $this->l2EntityCacheNormalizeKey($type, $id);',
        ];
        return implode("\n\n", [
            $this->method('containsEntity(string $type, array|int|string $id): bool', $regions === [] ? ['return false;'] : [
                ...$normalize,
                'return $key !== null && $this->l2EntityCacheLoadRow($type, $key) !== null;',
            ]),
            $this->method('evictEntity(string $type, array|int|string $id): void', $regions === [] ? [] : [
                ...$normalize,
                '$this->l2EntityCacheEvict($type, $key);',
            ]),
            $this->method('evictEntityRegion(string $type): void', $regions === [] ? [] : [
                '$this->l2EntityCacheEvictTypeRegion(ltrim($type, \'\\\\\'));',
            ]),
            $this->regions('entityCacheRegions', $regions),
        ]);
    }

    /** @param list<string> $regions */
    private function collections(array $regions): string
    {
        $normalize = [
            '$relationId = trim($relationId);',
            '$key = $this->l2CollectionCacheNormalizeKey($relationId, $params);',
        ];
        return implode("\n\n", [
            $this->method('containsCollection(string $relationId, array $params): bool', $regions === [] ? ['return false;'] : [
                ...$normalize,
                'return $key !== null && $this->l2CollectionCacheLoadRows($relationId, $key) !== null;',
            ]),
            $this->method('evictCollection(string $relationId, array $params): void', $regions === [] ? [] : [
                ...$normalize,
                '$this->l2CollectionCacheEvict($relationId, $key);',
            ]),
            $this->method('evictCollectionRegion(string $relationId): void', $regions === [] ? [] : [
                '$this->l2CollectionCacheEvictRelationRegion(trim($relationId));',
            ]),
            $this->regions('collectionCacheRegions', $regions),
        ]);
    }

    /** @param list<string> $regions */
    private function regions(string $method, array $regions): string
    {
        return $this->method($method . '(): array', [
            'return ' . $this->context->renderStringList($regions) . ';',
        ], '@return list<string>');
    }

    private function evictAll(MapperCachePlan $cache): string
    {
        $calls = [];
        if ($cache->needsQueryCache()) {
            $calls[] = '$this->evictQueryRegions();';
        }
        if ($cache->entities !== []) {
            $calls[] = '$this->l2EntityCacheEvictAllRegions();';
        }
        if ($cache->collectionRegions !== []) {
            $calls[] = '$this->l2CollectionCacheEvictAllRegions();';
        }
        return $this->method('evictAllRegions(): void', $calls);
    }

    /** @param list<string> $body */
    private function method(string $signature, array $body, ?string $doc = null): string
    {
        $writer = new CodeWriter(baseIndent: 4);
        if ($doc !== null) {
            $writer->line("/** {$doc} */");
        }
        $writer->line('public function ' . $signature);
        $writer->line('{');
        $writer->indent(static fn(CodeWriter $w) => $w->addLines($body));
        $writer->line('}');
        return $writer->toString();
    }

    private function entityKeys(): string
    {
        return <<<'PHP'
    private function l2EntityCacheNormalizeKey(string $type, array|int|string $id): ?string
    {
        $config = self::L2_ENTITY_CACHE_CONFIG[$type] ?? null;
        if ($config === null) {
            return null;
        }

        $idColumns = $config['idColumns'];
        if (!is_array($id)) {
            return count($idColumns) === 1 ? \Archetype\Mapper\IdentityKey::encode($id) : null;
        }

        return \Archetype\Codegen\Runtime\MapperHelper::buildKey($id, $idColumns, '');
    }
PHP;
    }

    private function collectionKeys(): string
    {
        return <<<'PHP'
    private function l2CollectionCacheNormalizeKey(string $relationId, array $params): ?string
    {
        $config = self::L2_COLLECTION_CACHE_CONFIG[$relationId] ?? null;
        if ($config === null) {
            return null;
        }
        $ordered = [];
        foreach ($config['paramOrder'] as $param) {
            if (!isset($params[$param])) {
                return null;
            }
            $ordered[$param] = $params[$param];
        }
        return $this->l2CollectionCacheKey($relationId, $ordered);
    }
PHP;
    }
}
