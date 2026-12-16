<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Planner\CollectionCacheMutationPlanner;
use Archetype\Codegen\Generator\Planner\EntityCacheRefreshPlanner;
use Archetype\Codegen\Generator\Planner\RelationPlanner;
use Archetype\Codegen\Generator\Planner\WriteGraphPlan;
use Archetype\Codegen\Generator\Renderer\MapperMethodRenderer;
use Archetype\Codegen\Generator\Renderer\LazyLoaderRenderer;
use Archetype\Codegen\Generator\Renderer\RelationCodeRenderer;
use Archetype\Codegen\Generator\Renderer\IdentityMapRenderer;
use Archetype\Codegen\Generator\Renderer\WriteGraphRenderer;
use Archetype\Codegen\Ir\MapperIr;

/**
 * @phpstan-import-type RelationConfig from L2CollectionCachePlanner
 */
final class MapperGenerator
{
    private RelationCodeRenderer $relationRenderer;
    private MapperMethodRenderer $methodRenderer;
    private LazyLoaderRenderer $lazyLoaderRenderer;
    private WriteGraphRenderer $writeGraphRenderer;
    private IdentityMapRenderer $identityMapRenderer;
    private L2CollectionCachePlanner $collectionCachePlanner;
    private CollectionCacheMutationPlanner $mutationPlanner;
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly TemplateRenderer $templates,
        private readonly RelationPlanner $relations,
    ) {
        $this->identityMapRenderer = new IdentityMapRenderer($this->context);
        $this->relationRenderer = new RelationCodeRenderer($this->context, $this->relations, $this->identityMapRenderer);
        $this->collectionCachePlanner = new L2CollectionCachePlanner($this->context);
        $this->mutationPlanner = new CollectionCacheMutationPlanner($this->context);
        $l2CacheSyncRenderer = new \Archetype\Codegen\Generator\Renderer\L2CacheSyncRenderer();
        $this->methodRenderer = new MapperMethodRenderer(
            $this->context, $this->relationRenderer, $this->mutationPlanner,
            $this->collectionCachePlanner, $l2CacheSyncRenderer, $this->identityMapRenderer,
        );
        $this->lazyLoaderRenderer = new LazyLoaderRenderer($this->context, $this->relationRenderer, $this->identityMapRenderer);
        $entityCacheRefreshPlanner = new EntityCacheRefreshPlanner($this->context);
        $this->writeGraphRenderer = new WriteGraphRenderer(
            $this->context, $this->mutationPlanner, $this->collectionCachePlanner, $l2CacheSyncRenderer,
            $entityCacheRefreshPlanner,
        );
    }

    public function render(
        MapperIr $mapper,
        string $mapperClass,
        string $dataAccessClass,
        string $objectConstructorClass
    ): string {
        $namespace = $this->context->namespaceOf($mapperClass);
        $class = $this->context->classNameOf($mapperClass);
        $dataAccessShort = $this->context->classNameOf($dataAccessClass);
        $objectConstructorShort = $this->context->classNameOf($objectConstructorClass);
        $entityCacheConfig = $this->buildEntityCacheConfig($mapper);
        $collectionCachePlan = $this->collectionCachePlanner->buildRelationConfigs($mapper);
        $collectionCacheConfig = $this->buildCollectionCacheRuntimeConfig($collectionCachePlan);
        $collectionCacheOwnerRelations = $this->collectionCachePlanner->buildOwnerRelationIdsByType($mapper);
        $collectionCacheTargetRelations = $this->collectionCachePlanner->buildTargetRelationIdsByType($mapper);
        $usesQueryCache = $mapper->queryCacheRegions() !== [];
        $usesEntityCache = $entityCacheConfig !== [];
        $usesCollectionCache = $collectionCacheConfig !== [];
        $usesL2 = $usesEntityCache || $usesCollectionCache;
        $usesL2CacheApi = $usesQueryCache || $usesEntityCache || $usesCollectionCache;

        $graph = new WriteGraphPlan($mapper);
        $rowSelects = $mapper->relationRowSelects();
        $methods = [];
        foreach ($mapper->getStatements() as $statement) {
            $methods[] = $this->methodRenderer->render(
                $statement,
                $mapper,
                $this->relations->forStatement($statement),
                $objectConstructorShort,
                isset($rowSelects[$statement->getId()]),
                $graph,
            );
        }
        $lazyMethods = $this->lazyLoaderRenderer->render($mapper);
        foreach ($lazyMethods as $method) {
            $methods[] = $method;
        }
        $identityMethods = $this->identityMapRenderer->render($mapper);
        foreach ($identityMethods as $method) {
            $methods[] = $method;
        }
        $identityInterfaceMethods = $this->identityMapRenderer->renderInterfaceMethods($mapper);
        foreach ($identityInterfaceMethods as $method) {
            $methods[] = $method;
        }
        foreach ($this->writeGraphRenderer->render($mapper, $graph) as $method) {
            $methods[] = $method;
        }

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        foreach ($methods as $method) {
            $bodyWriter->addBlock($method, $hasBody ? 2 : 0);
            $hasBody = true;
        }
        $body = $bodyWriter->toString();

        $interfaces = ['\\Archetype\\Mapper\\IdentityMapAware', '\\Archetype\\Mapper\\SnapshotAware'];
        if ($this->identityMapRenderer->shouldImplementInterface($mapper)) {
            $interfaces[] = '\\Archetype\\Mapper\\AttachMergeMapper';
        }
        if ($graph->enabled) {
            $interfaces[] = '\\Archetype\\Mapper\\WriteGraphMapper';
        }
        if ($usesL2CacheApi) {
            $interfaces[] = '\\Archetype\\Cache\\L2CacheApi';
        }
        $implements = ' implements ' . implode(', ', $interfaces);
        $mapperCtorL2Args = '';
        $mapperL2Properties = '';
        $l2Support = '';
        if ($usesL2) {
            $mapperCtorL2Args = ",\n        private readonly ?\\Archetype\\Cache\\L2CacheFactory \$l2CacheFactory = null,"
                . "\n        private readonly ?\\Archetype\\Cache\\L2CacheLogger \$l2CacheLogger = null";
        }
        if ($usesEntityCache) {
            $mapperL2Properties .= "\n\n    /** @var array<string, \\Archetype\\Cache\\RegionPersister|null> */\n"
                . "    private array \$l2EntityPersisters = [];";
            $l2Support .= "\n\n" . $this->renderEntityCacheSupport($entityCacheConfig);
        }
        if ($usesCollectionCache) {
            $mapperL2Properties .= "\n\n    /** @var array<string, \\Archetype\\Cache\\RegionPersister|null> */\n"
                . "    private array \$l2CollectionPersisters = [];";
            $l2Support .= "\n\n" . $this->renderCollectionCacheSupport(
                $collectionCacheConfig,
                $collectionCacheOwnerRelations,
                $collectionCacheTargetRelations,
                array_intersect(array_column($collectionCacheConfig, 'targetType'), array_keys($entityCacheConfig)) !== [],
            );
        }
        if ($usesL2CacheApi) {
            $l2Support .= "\n\n" . $this->renderL2CacheApiSupport(
                $usesQueryCache,
                $usesEntityCache,
                $usesCollectionCache
            );
        }

        return $this->templates->render('mapper.php.tpl', [
            'namespace' => $namespace,
            'class' => $class,
            'implements' => $implements,
            'dataAccessShort' => $dataAccessShort,
            'objectConstructorShort' => $objectConstructorShort,
            'mapperCtorL2Args' => $mapperCtorL2Args,
            'mapperL2Properties' => $mapperL2Properties,
            'l2Support' => $l2Support,
            'body' => $body,
        ]);
    }

    /**
     * @return array<string, array{
     *   usage:string,
     *   region:string,
     *   idColumns:string[],
     *   discriminatorColumn:?string,
     *   versionColumn:?string
     * }>
     */
    private function buildEntityCacheConfig(MapperIr $mapper): array
    {
        $config = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if (!$resultMap->hasCache()) {
                continue;
            }
            if ($resultMap->getIdColumns() === []) {
                continue;
            }
            $type = ltrim($resultMap->getIdentityType(), '\\');
            $usage = $resultMap->getCacheUsage();
            $region = $resultMap->getCacheRegion();
            if ($usage === null || $region === null) {
                continue;
            }
            $idColumns = $resultMap->getIdColumns();
            $discriminatorColumn = $resultMap->getDiscriminatorColumn();
            if ($discriminatorColumn === null) {
                $rootId = $resultMap->getDiscriminatorRootId();
                if ($rootId !== null) {
                    $rootMap = $mapper->getResultMap($rootId);
                    $discriminatorColumn = $rootMap?->getDiscriminatorColumn();
                }
            }
            $versionColumn = $this->resolveResultMapVersionColumn($mapper, $resultMap);

            $next = [
                'usage' => $usage,
                'region' => $region,
                'idColumns' => $idColumns,
                'discriminatorColumn' => $discriminatorColumn,
                'versionColumn' => $versionColumn,
            ];
            $existing = $config[$type] ?? null;
            if ($existing !== null) {
                if ($existing['usage'] !== $next['usage'] || $existing['region'] !== $next['region']) {
                    throw new \RuntimeException(
                        "Conflicting entity cache config for identity type '{$type}'."
                    );
                }
                if ($existing['idColumns'] !== $next['idColumns']) {
                    throw new \RuntimeException(
                        "Conflicting entity cache id columns for identity type '{$type}'."
                    );
                }
                if (
                    $existing['discriminatorColumn'] !== null
                    && $next['discriminatorColumn'] !== null
                    && $existing['discriminatorColumn'] !== $next['discriminatorColumn']
                ) {
                    throw new \RuntimeException(
                        "Conflicting entity cache discriminator columns for identity type '{$type}'."
                    );
                }
                if (
                    $existing['versionColumn'] !== null
                    && $next['versionColumn'] !== null
                    && $existing['versionColumn'] !== $next['versionColumn']
                ) {
                    throw new \RuntimeException(
                        "Conflicting entity cache version columns for identity type '{$type}'."
                    );
                }

                $config[$type] = [
                    'usage' => $existing['usage'],
                    'region' => $existing['region'],
                    'idColumns' => $existing['idColumns'],
                    'discriminatorColumn' => $existing['discriminatorColumn'] ?? $next['discriminatorColumn'],
                    'versionColumn' => $existing['versionColumn'] ?? $next['versionColumn'],
                ];
                continue;
            }

            $config[$type] = $next;
        }
        return $config;
    }

    /**
     * @param array<string,RelationConfig> $plan
     * @return array<string, array{
     *   usage:string,
     *   region:string,
     *   client:string,
     *   idColumns:string[],
     *   targetType:string,
     *   paramOrder:string[],
     *   targetLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   }
     * }>
     */
    private function buildCollectionCacheRuntimeConfig(array $plan): array
    {
        $config = [];
        foreach ($plan as $relationId => $entry) {
            $config[$relationId] = [
                'usage' => $entry['usage'],
                'region' => $entry['region'],
                'client' => $entry['client'],
                'idColumns' => $entry['idColumns'],
                'targetType' => $entry['targetType'],
                'paramOrder' => $entry['paramOrder'],
                'targetLookup' => $entry['targetLookup'],
            ];
        }

        return $config;
    }

    private function resolveResultMapVersionColumn(MapperIr $mapper, \Archetype\Codegen\Ir\ResultMapIr $resultMap): ?string
    {
        $versionProperty = null;
        foreach ($resultMap->getUpdateIds() as $statementId) {
            $statement = $mapper->getStatement($statementId);
            if ($statement === null || !$statement->isOptimisticLock()) {
                continue;
            }
            $candidate = $statement->getVersionProperty();
            if ($candidate === null) {
                continue;
            }
            if ($versionProperty !== null && $versionProperty !== $candidate) {
                throw new \RuntimeException(
                    "Conflicting optimistic lock versionProperty for resultMap '{$resultMap->getId()}'."
                );
            }
            $versionProperty = $candidate;
        }
        if ($versionProperty === null) {
            return null;
        }

        foreach ($resultMap->getFields() as $field) {
            if ($field->getProperty() === $versionProperty) {
                return $field->getColumn();
            }
        }

        return null;
    }

    /**
     * @param array<string, array{
     *   usage:string,
     *   region:string,
     *   idColumns:string[],
     *   discriminatorColumn:?string,
     *   versionColumn:?string
     * }> $config
     */
    private function renderEntityCacheSupport(array $config): string
    {
        $configLiteral = $this->context->renderArrayLiteral($config, 4);
        return <<<PHP
    /** @var array<string, array{
     *   usage:string,
     *   region:string,
     *   idColumns:string[],
     *   discriminatorColumn:?string,
     *   versionColumn:?string
     * }>
     */
    private const L2_ENTITY_CACHE_CONFIG = {$configLiteral};

    /**
     * @return array{
     *   usage:string,
     *   region:string,
     *   idColumns:string[],
     *   discriminatorColumn:?string,
     *   versionColumn:?string
     * }|null
     */
    private function l2EntityCacheEntryConfig(string \$type): ?array
    {
        \$config = self::L2_ENTITY_CACHE_CONFIG[\$type] ?? null;
        return is_array(\$config) ? \$config : null;
    }

    private function l2EntityCachePersister(string \$type): ?\\Archetype\\Cache\\RegionPersister
    {
        if (\$this->l2CacheFactory === null) {
            return null;
        }
        if (self::L2_ENTITY_CACHE_CONFIG === []) {
            return null;
        }
        if (array_key_exists(\$type, \$this->l2EntityPersisters)) {
            return \$this->l2EntityPersisters[\$type];
        }

        \$config = \$this->l2EntityCacheEntryConfig(\$type);
        if (\$config === null) {
            \$this->l2EntityPersisters[\$type] = null;
            return null;
        }

        \$persister = new \\Archetype\\Cache\\RegionPersister(
            \$this->l2CacheFactory->getEntityRegion(\$config['region']),
            \$config['usage'],
            \$this->l2CacheLogger,
        );
        \$this->l2EntityPersisters[\$type] = \$persister;
        return \$persister;
    }

    /**
     * @param array<string, mixed> \$row
     * @return array{row:array<string, mixed>, meta:array<string, mixed>}
     */
    private function l2EntityCacheBuildEntry(string \$type, string \$key, array \$row): array
    {
        \$config = self::L2_ENTITY_CACHE_CONFIG[\$type];
        \$id = [];
        foreach (\$config['idColumns'] as \$column) {
            \$id[\$column] = \$row[\$column] ?? null;
        }

        return [
            'row' => \$row,
            'meta' => [
                'type' => \$type,
                'key' => \$key,
                'id' => \$id,
                'disc' => \$config['discriminatorColumn'] === null ? null : (\$row[\$config['discriminatorColumn']] ?? null),
                'ver' => \$config['versionColumn'] === null ? null : (\$row[\$config['versionColumn']] ?? null),
            ],
        ];
    }

    private function l2EntityCacheReadEntryRow(string \$type, string \$key, mixed \$entry): ?array
    {
        if (!is_array(\$entry)) {
            return null;
        }
        \$row = \$entry['row'] ?? null;
        \$meta = \$entry['meta'] ?? null;
        if (!is_array(\$row) || !is_array(\$meta) || (\$meta['type'] ?? null) !== \$type || (\$meta['key'] ?? null) !== \$key) {
            return null;
        }

        \$config = self::L2_ENTITY_CACHE_CONFIG[\$type];
        \$id = \$meta['id'] ?? null;
        if (!is_array(\$id) || count(\$id) !== count(\$config['idColumns'])) {
            return null;
        }
        foreach (\$config['idColumns'] as \$column) {
            if (!is_scalar(\$row[\$column] ?? null) || (\$id[\$column] ?? null) !== \$row[\$column]) {
                return null;
            }
        }
        if (\\Archetype\\Codegen\\Runtime\\MapperHelper::buildKey(\$row, \$config['idColumns'], '') !== \$key) {
            return null;
        }

        \$disc = \$config['discriminatorColumn'];
        \$version = \$config['versionColumn'];
        if (\$disc !== null && (!array_key_exists(\$disc, \$row) || !array_key_exists('disc', \$meta) || \$meta['disc'] !== \$row[\$disc])) {
            return null;
        }
        if (\$version !== null && (!array_key_exists(\$version, \$row) || !array_key_exists('ver', \$meta) || \$meta['ver'] !== \$row[\$version])) {
            return null;
        }
        return \$row;
    }

    private function l2EntityCacheLoadRow(string \$type, string \$key): ?array
    {
        \$persister = \$this->l2EntityCachePersister(\$type);
        if (\$persister === null) {
            return null;
        }

        try {
            \$entry = \$persister->load(\$key);
        } catch (\\Throwable) {
            return null;
        }
        \$row = \$this->l2EntityCacheReadEntryRow(\$type, \$key, \$entry);
        if (\$row !== null) {
            return \$row;
        }
        if (is_array(\$entry)) {
            try {
                \$persister->evict(\$key);
            } catch (\\Throwable) {
                // Cache backend failure must not break read path.
            }
        }
        return null;
    }

    private function l2EntityCacheStoreRow(string \$type, string \$key, array \$row): void
    {
        \$persister = \$this->l2EntityCachePersister(\$type);
        if (\$persister === null) {
            return;
        }

        \$lifetime = 0;
        try {
            \$lifetime = \$this->l2CacheFactory?->getRegionsConfiguration()->getLifetime(\$persister->getRegionName()) ?? 0;
        } catch (\\Throwable) {
            \$lifetime = 0;
        }
        try {
            \$persister->store(\$key, \$this->l2EntityCacheBuildEntry(\$type, \$key, \$row), \$lifetime);
        } catch (\\Throwable) {
            // Cache backend failure must not break read/write path.
        }
    }

    private function l2EntityCacheEvict(string \$type, ?string \$key): void
    {
        if (\$key === null) {
            return;
        }

        \$persister = \$this->l2EntityCachePersister(\$type);
        if (\$persister === null) {
            return;
        }

        try {
            \$persister->evict(\$key);
        } catch (\\Throwable) {
            // Cache backend failure must not break write path.
        }
    }
PHP;
    }

    /**
     * @param array<string, array{
     *   usage:string,
     *   region:string,
     *   client:string,
     *   idColumns:string[],
     *   paramOrder:string[]
     * }> $config
     * @param array<string, string[]> $ownerRelations
     * @param array<string, string[]> $targetRelations
     */
    private function renderCollectionCacheSupport(
        array $config,
        array $ownerRelations,
        array $targetRelations,
        bool $hasCachedTargets,
    ): string
    {
        $configLiteral = $this->context->renderArrayLiteral($config, 4);
        $ownerRelationsLiteral = $this->context->renderArrayLiteral($ownerRelations, 4);
        $targetRelationsLiteral = $this->context->renderArrayLiteral($targetRelations, 4);
        $readTarget = $hasCachedTargets ? <<<'PHP'
            $row = $this->l2EntityCacheLoadRow($config['targetType'], $targetKey);
            if ($row !== null) {
                $rows[] = $row;
                continue;
            }

PHP : '';
        $storeTarget = $hasCachedTargets ? <<<'PHP'
            $this->l2EntityCacheStoreRow($config['targetType'], $targetKey, $row);

PHP : '';
        return <<<PHP
    /** @var array<string, array{
     *   usage:string,
     *   region:string,
     *   client:string,
     *   idColumns:string[],
     *   targetType:string,
     *   paramOrder:string[],
     *   targetLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   }
     * }>
     */
    private const L2_COLLECTION_CACHE_CONFIG = {$configLiteral};

    /** @var array<string, string[]> */
    private const L2_COLLECTION_CACHE_OWNER_RELATIONS = {$ownerRelationsLiteral};

    /** @var array<string, string[]> */
    private const L2_COLLECTION_CACHE_TARGET_RELATIONS = {$targetRelationsLiteral};

    /**
     * @return array{
     *   usage:string,
     *   region:string,
     *   client:string,
     *   idColumns:string[],
     *   targetType:string,
     *   paramOrder:string[],
     *   targetLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   }
     * }|null
     */
    private function l2CollectionCacheEntryConfig(string \$relationId): ?array
    {
        \$config = self::L2_COLLECTION_CACHE_CONFIG[\$relationId] ?? null;
        return is_array(\$config) ? \$config : null;
    }

    private function l2CollectionCachePersister(string \$relationId): ?\\Archetype\\Cache\\RegionPersister
    {
        if (\$this->l2CacheFactory === null) {
            return null;
        }
        if (self::L2_COLLECTION_CACHE_CONFIG === []) {
            return null;
        }
        if (array_key_exists(\$relationId, \$this->l2CollectionPersisters)) {
            return \$this->l2CollectionPersisters[\$relationId];
        }

        \$config = \$this->l2CollectionCacheEntryConfig(\$relationId);
        if (\$config === null) {
            \$this->l2CollectionPersisters[\$relationId] = null;
            return null;
        }

        \$persister = new \\Archetype\\Cache\\RegionPersister(
            \$this->l2CacheFactory->getCollectionRegion(\$config['region']),
            \$config['usage'],
            \$this->l2CacheLogger,
        );
        \$this->l2CollectionPersisters[\$relationId] = \$persister;
        return \$persister;
    }

    /**
     * @return string[]
     */
    private function l2CollectionCacheOwnerRelationIds(string \$type): array
    {
        \$relationIds = self::L2_COLLECTION_CACHE_OWNER_RELATIONS[ltrim(\$type, '\\\\')] ?? null;
        if (!is_array(\$relationIds)) {
            return [];
        }

        \$result = [];
        foreach (\$relationIds as \$relationId) {
            if (is_string(\$relationId) && \$relationId !== '') {
                \$result[] = \$relationId;
            }
        }

        return \$result;
    }

    /**
     * @return string[]
     */
    private function l2CollectionCacheTargetRelationIds(string \$type): array
    {
        \$relationIds = self::L2_COLLECTION_CACHE_TARGET_RELATIONS[ltrim(\$type, '\\\\')] ?? null;
        if (!is_array(\$relationIds)) {
            return [];
        }

        \$result = [];
        foreach (\$relationIds as \$relationId) {
            if (is_string(\$relationId) && \$relationId !== '') {
                \$result[] = \$relationId;
            }
        }

        return \$result;
    }

    private function l2CollectionCacheEvict(string \$relationId, ?string \$key): void
    {
        if (\$key === null || \$key === '') {
            return;
        }

        \$persister = \$this->l2CollectionCachePersister(\$relationId);
        if (\$persister === null) {
            return;
        }

        try {
            \$persister->evict(\$key);
        } catch (\\Throwable) {
            // Cache backend failure must not break write path.
        }
    }

    private function l2CollectionCacheEvictRelationRegion(string \$relationId): void
    {
        \$persister = \$this->l2CollectionCachePersister(\$relationId);
        if (\$persister === null) {
            return;
        }

        try {
            \$persister->evictRegion();
        } catch (\\Throwable) {
            // Cache backend failure must not break write path.
        }
    }

    /**
     * @param string[] \$relationIds
     */
    private function l2CollectionCacheEvictRegions(array \$relationIds): void
    {
        \$evictedRegions = [];
        foreach (\$relationIds as \$relationId) {
            if (!is_string(\$relationId) || \$relationId === '') {
                continue;
            }
            \$persister = \$this->l2CollectionCachePersister(\$relationId);
            if (\$persister === null) {
                continue;
            }

            \$region = \$persister->getRegionName();
            if (\$region === '' || isset(\$evictedRegions[\$region])) {
                continue;
            }
            \$evictedRegions[\$region] = true;

            try {
                \$persister->evictRegion();
            } catch (\\Throwable) {
                // Cache backend failure must not break write path.
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function l2CollectionCacheReadEntryIds(string \$relationId, string \$key, mixed \$entry): ?array
    {
        if (!is_array(\$entry)) {
            return null;
        }

        \$ids = \$entry['ids'] ?? null;
        \$meta = \$entry['meta'] ?? null;
        if (!is_array(\$ids) || !array_is_list(\$ids) || !is_array(\$meta)
            || (\$meta['relation'] ?? null) !== \$relationId || (\$meta['key'] ?? null) !== \$key) {
            return null;
        }

        \$idColumns = self::L2_COLLECTION_CACHE_CONFIG[\$relationId]['idColumns'];
        foreach (\$ids as \$id) {
            if (!is_array(\$id) || count(\$id) !== count(\$idColumns)) {
                return null;
            }
            foreach (\$idColumns as \$column) {
                if (!is_scalar(\$id[\$column] ?? null)) {
                    return null;
                }
            }
        }
        return \$ids;
    }

    /**
     * @param array<string, mixed> \$id
     */
    private function l2CollectionCacheLoadTargetRow(string \$relationId, array \$id): ?array
    {
        \$config = \$this->l2CollectionCacheEntryConfig(\$relationId);
        \$lookup = \$config['targetLookup'];
        if (\$lookup === null) {
            return null;
        }

        \$statementId = \$lookup['statementId'];
        \$args = [];
        foreach (\$lookup['paramOrder'] as \$paramName) {
            \$args[] = \$id[\$lookup['paramColumns'][\$paramName]];
        }

        try {
            \$rows = \$this->dataAccess->{\$statementId}(...\$args);
        } catch (\\Throwable) {
            return null;
        }

        \$row = is_array(\$rows) ? (\$rows[0] ?? null) : null;
        return is_array(\$row) ? \$row : null;
    }

    /**
     * @param array<int, array<string, mixed>> \$ids
     * @return array<array<string, mixed>>|null
     */
    private function l2CollectionCacheHydrateRows(string \$relationId, array \$ids): ?array
    {
        \$config = self::L2_COLLECTION_CACHE_CONFIG[\$relationId];
        \$idColumns = \$config['idColumns'];
        \$rows = [];
        foreach (\$ids as \$id) {
            \$targetKey = \\Archetype\\Codegen\\Runtime\\MapperHelper::buildKey(\$id, \$idColumns, '');
            if (\$targetKey === null) {
                return null;
            }

{$readTarget}            \$row = \$this->l2CollectionCacheLoadTargetRow(\$relationId, \$id);
            if (\$row === null || \\Archetype\\Codegen\\Runtime\\MapperHelper::buildKey(\$row, \$idColumns, '') !== \$targetKey) {
                return null;
            }
{$storeTarget}            \$rows[] = \$row;
        }

        return \$rows;
    }

    /**
     * @param array<string, mixed> \$params
     */
    private function l2CollectionCacheKey(string \$relationId, array \$params): string
    {
        foreach (\$params as \$name => \$value) {
            if (is_string(\$value) && (string)(int)\$value === \$value) {
                \$params[\$name] = (int)\$value;
            }
        }
        return md5(\$relationId . "\\0" . serialize(\$params));
    }

    private function l2CollectionCacheReadPersister(string \$relationId): ?\\Archetype\\Cache\\RegionPersister
    {
        \$config = \$this->l2CollectionCacheEntryConfig(\$relationId);
        if (\$this->l2CacheFactory === null || \$config === null
            || \$this->dataAccess->transactionExecutor(\$config['client'])->getLevel() > 0) {
            return null;
        }
        return \$this->l2CollectionCachePersister(\$relationId);
    }

    /**
     * @return array<array<string, mixed>>|null
     */
    private function l2CollectionCacheLoadRows(string \$relationId, string \$key): ?array
    {
        \$persister = \$this->l2CollectionCacheReadPersister(\$relationId);
        if (\$persister === null) {
            return null;
        }

        try {
            \$entry = \$persister->load(\$key);
        } catch (\\Throwable) {
            return null;
        }

        \$ids = \$this->l2CollectionCacheReadEntryIds(\$relationId, \$key, \$entry);
        if (\$ids !== null) {
            \$rows = \$this->l2CollectionCacheHydrateRows(\$relationId, \$ids);
            if (\$rows !== null) {
                return \$rows;
            }
            // The owner may now reference a different set of IDs. Rebuild even a read-only entry.
        }
        if (is_array(\$entry)) {
            try {
                \$persister->evict(\$key);
            } catch (\\Throwable) {
                // Cache backend failure must not break read path.
            }
        }
        return null;
    }

    /**
     * @param array<array<string, mixed>> \$rows
     */
    private function l2CollectionCacheStoreRows(string \$relationId, string \$key, array \$rows): void
    {
        \$persister = \$this->l2CollectionCacheReadPersister(\$relationId);
        if (\$persister === null) {
            return;
        }

        \$config = self::L2_COLLECTION_CACHE_CONFIG[\$relationId];
        \$ids = [];
        foreach (\$rows as \$row) {
            \$id = [];
            foreach (\$config['idColumns'] as \$column) {
                if (!is_scalar(\$row[\$column] ?? null)) {
                    return;
                }
                \$id[\$column] = \$row[\$column];
            }
            \$targetKey = \\Archetype\\Mapper\\IdentityKey::encode(\$id);
            if (\$targetKey === null) {
                return;
            }
{$storeTarget}            \$ids[] = \$id;
        }
        \$entry = ['ids' => \$ids, 'meta' => ['relation' => \$relationId, 'key' => \$key]];

        \$lifetime = 0;
        try {
            \$lifetime = \$this->l2CacheFactory?->getRegionsConfiguration()->getLifetime(\$persister->getRegionName()) ?? 0;
        } catch (\\Throwable) {
            \$lifetime = 0;
        }

        try {
            \$persister->store(\$key, \$entry, \$lifetime);
        } catch (\\Throwable) {
            // Cache backend failure must not break read/write path.
        }
    }
PHP;
    }

    private function renderL2CacheApiSupport(
        bool $usesQueryCache,
        bool $usesEntityCache,
        bool $usesCollectionCache
    ): string {
        $parts = [];

        if ($usesEntityCache) {
            $parts[] = <<<'PHP'
    private function l2EntityCacheNormalizeKey(string $type, array|int|string $id): ?string
    {
        $config = $this->l2EntityCacheEntryConfig($type);
        if ($config === null) {
            return null;
        }

        $idColumns = is_array($config['idColumns'] ?? null) ? $config['idColumns'] : [];
        if (!is_array($id)) {
            return count($idColumns) === 1 ? \Archetype\Mapper\IdentityKey::encode($id) : null;
        }

        return \Archetype\Codegen\Runtime\MapperHelper::buildKey($id, $idColumns, '');
    }

    private function l2EntityCacheContains(string $type, ?string $key): bool
    {
        if ($key === null) {
            return false;
        }

        return $this->l2EntityCacheLoadRow($type, $key) !== null;
    }

    private function l2EntityCacheEvictTypeRegion(string $type): void
    {
        $persister = $this->l2EntityCachePersister($type);
        if ($persister === null) {
            return;
        }

        try {
            $persister->evictRegion();
        } catch (\Throwable) {
            // Cache backend failure must not break manual eviction path.
        }
    }

    private function l2EntityCacheEvictAllRegions(): void
    {
        $evictedRegions = [];
        foreach (array_keys(self::L2_ENTITY_CACHE_CONFIG) as $type) {
            if (!is_string($type) || $type === '') {
                continue;
            }

            $persister = $this->l2EntityCachePersister($type);
            if ($persister === null) {
                continue;
            }

            $region = $persister->getRegionName();
            if ($region === '' || isset($evictedRegions[$region])) {
                continue;
            }
            $evictedRegions[$region] = true;

            try {
                $persister->evictRegion();
            } catch (\Throwable) {
                // Cache backend failure must not break manual eviction path.
            }
        }
    }
PHP;
        }

        if ($usesCollectionCache) {
            $parts[] = <<<'PHP'
    private function l2CollectionCacheNormalizeKey(string $relationId, array $params): ?string
    {
        $config = $this->l2CollectionCacheEntryConfig($relationId);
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

    private function l2CollectionCacheContains(string $relationId, ?string $key): bool
    {
        if ($key === null || $key === '') {
            return false;
        }

        return $this->l2CollectionCacheLoadRows($relationId, $key) !== null;
    }

    private function l2CollectionCacheEvictAllRegions(): void
    {
        $this->l2CollectionCacheEvictRegions(array_keys(self::L2_COLLECTION_CACHE_CONFIG));
    }
PHP;
        }

        if ($usesQueryCache) {
            $queryCacheRegionsMethod = <<<'PHP'
    /**
     * @return list<string>
     */
    public function queryCacheRegions(): array
    {
        return $this->dataAccess->queryCache()->regions;
    }

    /**
     * @param list<string>|null $regions
     */
    public function evictQueryRegions(?array $regions = null): void
    {
        $this->dataAccess->queryCache()->invalidate(regions: $regions);
    }
PHP;
        } else {
            $queryCacheRegionsMethod = <<<'PHP'
    /**
     * @return list<string>
     */
    public function queryCacheRegions(): array
    {
        return [];
    }

    /**
     * @param list<string>|null $regions
     */
    public function evictQueryRegions(?array $regions = null): void
    {
    }
PHP;
        }
        $parts[] = $queryCacheRegionsMethod;

        if ($usesEntityCache) {
            $parts[] = <<<'PHP'
    public function containsEntity(string $type, array|int|string $id): bool
    {
        $type = ltrim($type, '\\');
        $key = $this->l2EntityCacheNormalizeKey($type, $id);
        return $this->l2EntityCacheContains($type, $key);
    }

    public function evictEntity(string $type, array|int|string $id): void
    {
        $type = ltrim($type, '\\');
        $key = $this->l2EntityCacheNormalizeKey($type, $id);
        $this->l2EntityCacheEvict($type, $key);
    }

    public function evictEntityRegion(string $type): void
    {
        $this->l2EntityCacheEvictTypeRegion(ltrim($type, '\\'));
    }

    /**
     * @return list<string>
     */
    public function entityCacheRegions(): array
    {
        $regions = [];
        foreach (self::L2_ENTITY_CACHE_CONFIG as $config) {
            $region = $config['region'] ?? null;
            if (is_string($region) && $region !== '') {
                $regions[$region] = true;
            }
        }

        $list = array_keys($regions);
        sort($list, SORT_STRING);
        return $list;
    }
PHP;
        } else {
            $parts[] = <<<'PHP'
    public function containsEntity(string $type, array|int|string $id): bool
    {
        return false;
    }

    public function evictEntity(string $type, array|int|string $id): void
    {
    }

    public function evictEntityRegion(string $type): void
    {
    }

    /**
     * @return list<string>
     */
    public function entityCacheRegions(): array
    {
        return [];
    }
PHP;
        }

        if ($usesCollectionCache) {
            $parts[] = <<<'PHP'
    public function containsCollection(string $relationId, array $params): bool
    {
        $relationId = trim($relationId);
        $key = $this->l2CollectionCacheNormalizeKey($relationId, $params);
        return $this->l2CollectionCacheContains($relationId, $key);
    }

    public function evictCollection(string $relationId, array $params): void
    {
        $relationId = trim($relationId);
        $key = $this->l2CollectionCacheNormalizeKey($relationId, $params);
        $this->l2CollectionCacheEvict($relationId, $key);
    }

    public function evictCollectionRegion(string $relationId): void
    {
        $this->l2CollectionCacheEvictRelationRegion(trim($relationId));
    }

    /**
     * @return list<string>
     */
    public function collectionCacheRegions(): array
    {
        $regions = [];
        foreach (self::L2_COLLECTION_CACHE_CONFIG as $config) {
            $region = $config['region'] ?? null;
            if (is_string($region) && $region !== '') {
                $regions[$region] = true;
            }
        }

        $list = array_keys($regions);
        sort($list, SORT_STRING);
        return $list;
    }
PHP;
        } else {
            $parts[] = <<<'PHP'
    public function containsCollection(string $relationId, array $params): bool
    {
        return false;
    }

    public function evictCollection(string $relationId, array $params): void
    {
    }

    public function evictCollectionRegion(string $relationId): void
    {
    }

    /**
     * @return list<string>
     */
    public function collectionCacheRegions(): array
    {
        return [];
    }
PHP;
        }

        $evictAllLines = [];
        if ($usesQueryCache) {
            $evictAllLines[] = '        $this->evictQueryRegions();';
        }
        if ($usesEntityCache) {
            $evictAllLines[] = '        $this->l2EntityCacheEvictAllRegions();';
        }
        if ($usesCollectionCache) {
            $evictAllLines[] = '        $this->l2CollectionCacheEvictAllRegions();';
        }
        if ($evictAllLines === []) {
            $evictAllLines[] = '        return;';
        }
        $parts[] = "    public function evictAllRegions(): void\n    {\n"
            . implode("\n", $evictAllLines)
            . "\n    }";

        return implode("\n\n", $parts);
    }
}
