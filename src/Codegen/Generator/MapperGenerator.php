<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Planner\CollectionCacheMutationPlanner;
use Archetype\Codegen\Generator\Planner\EntityCacheRefreshPlanner;
use Archetype\Codegen\Generator\Renderer\MapperMethodRenderer;
use Archetype\Codegen\Generator\Renderer\LazyLoaderRenderer;
use Archetype\Codegen\Generator\Renderer\RelationCodeRenderer;
use Archetype\Codegen\Generator\Renderer\IdentityMapRenderer;
use Archetype\Codegen\Generator\Renderer\WriteGraphRenderer;
use Archetype\Codegen\Ir\MapperIr;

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
        private readonly TemplateRenderer $templates
    ) {
        $this->relationRenderer = new RelationCodeRenderer($this->context);
        $this->collectionCachePlanner = new L2CollectionCachePlanner($this->context);
        $this->mutationPlanner = new CollectionCacheMutationPlanner($this->collectionCachePlanner, $this->context);
        $l2CacheSyncRenderer = new \Archetype\Codegen\Generator\Renderer\L2CacheSyncRenderer();
        $this->methodRenderer = new MapperMethodRenderer(
            $this->context, $this->relationRenderer, $this->mutationPlanner,
            $this->collectionCachePlanner, $l2CacheSyncRenderer,
        );
        $this->lazyLoaderRenderer = new LazyLoaderRenderer($this->context);
        $entityCacheRefreshPlanner = new EntityCacheRefreshPlanner($this->context);
        $this->writeGraphRenderer = new WriteGraphRenderer(
            $this->context, $this->mutationPlanner, $this->collectionCachePlanner, $l2CacheSyncRenderer,
            $entityCacheRefreshPlanner,
        );
        $this->identityMapRenderer = new IdentityMapRenderer($this->context);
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
        $usesQueryCache = $this->mapperUsesResultCache($mapper);
        $usesEntityCache = $entityCacheConfig !== [];
        $usesCollectionCache = $collectionCacheConfig !== [];
        $usesL2 = $usesEntityCache || $usesCollectionCache;
        $usesL2CacheApi = $usesQueryCache || $usesEntityCache || $usesCollectionCache;

        $methods = [];
        foreach ($mapper->getStatements() as $statement) {
            $methods[] = $this->methodRenderer->render($statement, $mapper);
        }
        $lazyMethods = $this->lazyLoaderRenderer->render($mapper, $mapperClass);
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
        $writeMethods = $this->writeGraphRenderer->render($mapper);
        foreach ($writeMethods as $method) {
            $methods[] = $method;
        }
        $interfaceMethods = $this->writeGraphRenderer->renderInterfaceMethods($mapper);
        foreach ($interfaceMethods as $method) {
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
        if ($this->writeGraphRenderer->shouldImplementInterface($mapper)) {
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
            $mapperL2Properties .= "\n\n    /** @var array<string, \\Archetype\\Cache\\CachedEntityPersister|null> */\n"
                . "    private array \$l2EntityPersisters = [];";
            $l2Support .= "\n\n" . $this->renderEntityCacheSupport($entityCacheConfig);
        }
        if ($usesCollectionCache) {
            $mapperL2Properties .= "\n\n    /** @var array<string, \\Archetype\\Cache\\CachedCollectionPersister|null> */\n"
                . "    private array \$l2CollectionPersisters = [];";
            $l2Support .= "\n\n" . $this->renderCollectionCacheSupport(
                $collectionCacheConfig,
                $collectionCacheOwnerRelations,
                $collectionCacheTargetRelations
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

    private function mapperUsesResultCache(MapperIr $mapper): bool
    {
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() === \Archetype\Codegen\Ir\StatementIr::KIND_SELECT
                && $statement->getResultCacheTtl() !== null
            ) {
                return true;
            }
        }

        return false;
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
            if ($this->context->resultMapIdColumns($resultMap) === []) {
                continue;
            }
            $type = ltrim($resultMap->getIdentityType(), '\\');
            $usage = $resultMap->getCacheUsage();
            $region = $resultMap->getCacheRegion();
            if ($usage === null || $region === null) {
                continue;
            }
            $idColumns = $this->context->resultMapIdColumns($resultMap);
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
     * @param array<string, array{
     *   usage:string,
     *   region:string,
     *   idColumns:string[],
     *   ownerType:string,
     *   targetType:string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>,
     *   ownerProperties:?array<string, string>,
     *   targetProperties:?array<string, string>,
     *   targetLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   }
     * }> $plan
     * @return array<string, array{
     *   usage:string,
     *   region:string,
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

    private function l2EntityCachePersister(string \$type): ?\\Archetype\\Cache\\CachedEntityPersister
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

        \$usage = (string)(\$config['usage'] ?? '');
        \$region = (string)(\$config['region'] ?? '');
        if (\$usage === '' || \$region === '') {
            \$this->l2EntityPersisters[\$type] = null;
            return null;
        }

        \$regionInstance = \$this->l2CacheFactory->getEntityRegion(\$region);
        \$persister = match (\$usage) {
            'read_only' => new \\Archetype\\Cache\\ReadOnlyCachedEntityPersister(\$regionInstance, \$this->l2CacheLogger),
            'nonstrict_read_write' => new \\Archetype\\Cache\\NonStrictReadWriteCachedEntityPersister(\$regionInstance, \$this->l2CacheLogger),
            'read_write' => \$regionInstance instanceof \\Archetype\\Cache\\ConcurrentRegion
                ? new \\Archetype\\Cache\\ReadWriteCachedEntityPersister(\$regionInstance, \$this->l2CacheLogger)
                : throw new \\RuntimeException(
                    "Entity cache region '{\$region}' for type '{\$type}' must implement ConcurrentRegion for read_write usage."
                ),
            default => throw new \\RuntimeException("Unsupported entity cache usage '{\$usage}' for type '{\$type}'."),
        };

        \$this->l2EntityPersisters[\$type] = \$persister;
        return \$persister;
    }

    /**
     * @param array<string, mixed> \$row
     * @return array{row:array<string, mixed>, meta:array<string, mixed>}
     */
    private function l2EntityCacheBuildEntry(string \$type, string \$key, array \$row): array
    {
        \$config = \$this->l2EntityCacheEntryConfig(\$type);
        \$idColumns = is_array(\$config['idColumns'] ?? null) ? \$config['idColumns'] : [];
        \$id = [];
        foreach (\$idColumns as \$column) {
            if (!is_string(\$column) || \$column === '') {
                continue;
            }
            \$id[\$column] = \$row[\$column] ?? null;
        }

        \$discColumn = is_string(\$config['discriminatorColumn'] ?? null) ? (string)\$config['discriminatorColumn'] : '';
        \$versionColumn = is_string(\$config['versionColumn'] ?? null) ? (string)\$config['versionColumn'] : '';

        return [
            'row' => \$row,
            'meta' => [
                'type' => \$type,
                'key' => \$key,
                'id' => \$id,
                'disc' => \$discColumn !== '' ? (\$row[\$discColumn] ?? null) : null,
                'ver' => \$versionColumn !== '' ? (\$row[\$versionColumn] ?? null) : null,
            ],
        ];
    }

    private function l2EntityCacheReadEntryRow(string \$type, string \$key, mixed \$entry): ?array
    {
        if (!is_array(\$entry)) {
            return null;
        }
        \$row = \$entry['row'] ?? null;
        if (!is_array(\$row)) {
            return null;
        }

        \$meta = \$entry['meta'] ?? null;
        if (\$meta === null) {
            // Backward-compat with legacy entry format: ['row' => ...].
            return \$row;
        }
        if (!is_array(\$meta)) {
            return null;
        }

        \$metaType = \$meta['type'] ?? null;
        \$metaKey = \$meta['key'] ?? null;
        if (!is_string(\$metaType) || \$metaType !== \$type) {
            return null;
        }
        if (!is_string(\$metaKey) || \$metaKey !== \$key) {
            return null;
        }

        \$metaId = \$meta['id'] ?? null;
        if (\$metaId !== null) {
            if (!is_array(\$metaId)) {
                return null;
            }
            foreach (\$metaId as \$column => \$value) {
                if (!is_string(\$column) || \$column === '') {
                    return null;
                }
                if (!array_key_exists(\$column, \$row) || \$row[\$column] !== \$value) {
                    return null;
                }
            }
        }

        \$config = \$this->l2EntityCacheEntryConfig(\$type);
        if (\$config === null) {
            return \$row;
        }

        \$discColumn = \$config['discriminatorColumn'] ?? null;
        if (is_string(\$discColumn) && \$discColumn !== '' && array_key_exists('disc', \$meta)) {
            if (!array_key_exists(\$discColumn, \$row) || \$row[\$discColumn] !== \$meta['disc']) {
                return null;
            }
        }

        \$versionColumn = \$config['versionColumn'] ?? null;
        if (is_string(\$versionColumn) && \$versionColumn !== '' && array_key_exists('ver', \$meta)) {
            if (!array_key_exists(\$versionColumn, \$row) || \$row[\$versionColumn] !== \$meta['ver']) {
                return null;
            }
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
     *   idColumns:string[],
     *   paramOrder:string[]
     * }> $config
     * @param array<string, string[]> $ownerRelations
     * @param array<string, string[]> $targetRelations
     */
    private function renderCollectionCacheSupport(
        array $config,
        array $ownerRelations,
        array $targetRelations
    ): string
    {
        $configLiteral = $this->context->renderArrayLiteral($config, 4);
        $ownerRelationsLiteral = $this->context->renderArrayLiteral($ownerRelations, 4);
        $targetRelationsLiteral = $this->context->renderArrayLiteral($targetRelations, 4);
        return <<<PHP
    /** @var array<string, array{
     *   usage:string,
     *   region:string,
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

    private function l2CollectionCachePersister(string \$relationId): ?\\Archetype\\Cache\\CachedCollectionPersister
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

        \$usage = (string)(\$config['usage'] ?? '');
        \$region = (string)(\$config['region'] ?? '');
        if (\$usage === '' || \$region === '') {
            \$this->l2CollectionPersisters[\$relationId] = null;
            return null;
        }

        \$regionInstance = \$this->l2CacheFactory->getCollectionRegion(\$region);
        \$persister = match (\$usage) {
            'read_only' => new \\Archetype\\Cache\\ReadOnlyCachedCollectionPersister(\$regionInstance, \$this->l2CacheLogger),
            'nonstrict_read_write' => new \\Archetype\\Cache\\NonStrictReadWriteCachedCollectionPersister(\$regionInstance, \$this->l2CacheLogger),
            'read_write' => \$regionInstance instanceof \\Archetype\\Cache\\ConcurrentRegion
                ? new \\Archetype\\Cache\\ReadWriteCachedCollectionPersister(\$regionInstance, \$this->l2CacheLogger)
                : throw new \\RuntimeException(
                    "Collection cache region '{\$region}' for relation '{\$relationId}' must implement ConcurrentRegion for read_write usage."
                ),
            default => throw new \\RuntimeException(
                "Unsupported collection cache usage '{\$usage}' for relation '{\$relationId}'."
            ),
        };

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
     * @param array<array<string, mixed>> \$rows
     * @return array{ids:array<int, array<string, mixed>>, meta:array<string, mixed>}
     */
    private function l2CollectionCacheBuildEntry(string \$relationId, string \$key, array \$rows): array
    {
        \$config = \$this->l2CollectionCacheEntryConfig(\$relationId);
        \$idColumns = is_array(\$config['idColumns'] ?? null) ? \$config['idColumns'] : [];
        \$ids = [];
        foreach (\$rows as \$row) {
            if (!is_array(\$row)) {
                continue;
            }
            \$id = [];
            foreach (\$idColumns as \$column) {
                if (!is_string(\$column) || \$column === '') {
                    continue;
                }
                \$id[\$column] = \$row[\$column] ?? null;
            }
            \$ids[] = \$id;
        }

        return [
            'ids' => \$ids,
            'meta' => [
                'relation' => \$relationId,
                'key' => \$key,
            ],
        ];
    }

    private function l2CollectionCacheReadEntryRows(string \$relationId, string \$key, mixed \$entry): ?array
    {
        if (!is_array(\$entry)) {
            return null;
        }

        \$rows = \$entry['rows'] ?? null;
        if (!is_array(\$rows)) {
            return null;
        }
        foreach (\$rows as \$row) {
            if (!is_array(\$row)) {
                return null;
            }
        }

        \$meta = \$entry['meta'] ?? null;
        if (\$meta === null) {
            return \$rows;
        }
        if (!is_array(\$meta)) {
            return null;
        }

        \$metaRelation = \$meta['relation'] ?? null;
        \$metaKey = \$meta['key'] ?? null;
        if (!is_string(\$metaRelation) || \$metaRelation !== \$relationId) {
            return null;
        }
        if (!is_string(\$metaKey) || \$metaKey !== \$key) {
            return null;
        }

        \$metaIds = \$meta['ids'] ?? null;
        if (\$metaIds !== null) {
            if (!is_array(\$metaIds) || count(\$metaIds) !== count(\$rows)) {
                return null;
            }
            foreach (\$metaIds as \$idx => \$id) {
                if (!is_array(\$id)) {
                    return null;
                }
                \$row = \$rows[\$idx] ?? null;
                if (!is_array(\$row)) {
                    return null;
                }
                foreach (\$id as \$column => \$value) {
                    if (!is_string(\$column) || \$column === '') {
                        return null;
                    }
                    if (!array_key_exists(\$column, \$row) || \$row[\$column] !== \$value) {
                        return null;
                    }
                }
            }
        }

        return \$rows;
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
        if (!is_array(\$ids)) {
            return null;
        }

        \$meta = \$entry['meta'] ?? null;
        if (!is_array(\$meta)) {
            return null;
        }

        \$metaRelation = \$meta['relation'] ?? null;
        \$metaKey = \$meta['key'] ?? null;
        if (!is_string(\$metaRelation) || \$metaRelation !== \$relationId) {
            return null;
        }
        if (!is_string(\$metaKey) || \$metaKey !== \$key) {
            return null;
        }

        \$config = \$this->l2CollectionCacheEntryConfig(\$relationId);
        \$idColumns = is_array(\$config['idColumns'] ?? null) ? \$config['idColumns'] : [];
        foreach (\$ids as \$id) {
            if (!is_array(\$id)) {
                return null;
            }
            foreach (\$idColumns as \$column) {
                if (!is_string(\$column) || \$column === '' || !array_key_exists(\$column, \$id)) {
                    return null;
                }
            }
        }

        return \$ids;
    }

    /**
     * @param string[] \$idColumns
     * @param array<string, mixed> \$id
     */
    private function l2CollectionCacheTargetKey(array \$idColumns, array \$id): ?string
    {
        if (\$idColumns === []) {
            return null;
        }

        \$parts = [];
        foreach (\$idColumns as \$column) {
            if (!is_string(\$column) || \$column === '' || !array_key_exists(\$column, \$id)) {
                return null;
            }
            \$value = \$id[\$column];
            if (\$value === null || \$value === '' || \$value === 0) {
                return null;
            }
            \$parts[] = (string)\$value;
        }

        return implode('|', \$parts);
    }

    private function l2CollectionCacheLoadTargetCachedRow(string \$targetType, string \$key): ?array
    {
        if (\$targetType === '' || \$key === '') {
            return null;
        }
        if (!method_exists(\$this, 'l2EntityCacheEntryConfig') || !method_exists(\$this, 'l2EntityCacheLoadRow')) {
            return null;
        }
        if (\$this->l2EntityCacheEntryConfig(\$targetType) === null) {
            return null;
        }

        return \$this->l2EntityCacheLoadRow(\$targetType, \$key);
    }

    /**
     * @param array<string, mixed> \$row
     */
    private function l2CollectionCacheStoreTargetCachedRow(string \$targetType, string \$key, array \$row): void
    {
        if (\$targetType === '' || \$key === '') {
            return;
        }
        if (!method_exists(\$this, 'l2EntityCacheEntryConfig') || !method_exists(\$this, 'l2EntityCacheStoreRow')) {
            return;
        }
        if (\$this->l2EntityCacheEntryConfig(\$targetType) === null) {
            return;
        }

        \$this->l2EntityCacheStoreRow(\$targetType, \$key, \$row);
    }

    /**
     * @param array<string, mixed> \$id
     */
    private function l2CollectionCacheLoadTargetRow(string \$relationId, array \$id): ?array
    {
        \$config = \$this->l2CollectionCacheEntryConfig(\$relationId);
        \$lookup = is_array(\$config['targetLookup'] ?? null) ? \$config['targetLookup'] : null;
        if (\$lookup === null) {
            return null;
        }

        \$statementId = is_string(\$lookup['statementId'] ?? null) ? \$lookup['statementId'] : '';
        \$paramOrder = is_array(\$lookup['paramOrder'] ?? null) ? \$lookup['paramOrder'] : [];
        \$paramColumns = is_array(\$lookup['paramColumns'] ?? null) ? \$lookup['paramColumns'] : [];
        if (\$statementId === '' || \$paramOrder === [] || \$paramColumns === []) {
            return null;
        }

        \$args = [];
        foreach (\$paramOrder as \$paramName) {
            if (!is_string(\$paramName) || \$paramName === '') {
                return null;
            }

            \$column = \$paramColumns[\$paramName] ?? null;
            if (!is_string(\$column) || \$column === '' || !array_key_exists(\$column, \$id)) {
                return null;
            }

            \$args[] = \$id[\$column];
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
        \$config = \$this->l2CollectionCacheEntryConfig(\$relationId);
        if (\$config === null) {
            return null;
        }

        \$idColumns = is_array(\$config['idColumns'] ?? null) ? \$config['idColumns'] : [];
        \$targetType = is_string(\$config['targetType'] ?? null) ? \$config['targetType'] : '';
        if (\$idColumns === []) {
            return null;
        }

        \$rows = [];
        foreach (\$ids as \$id) {
            \$targetKey = \$this->l2CollectionCacheTargetKey(\$idColumns, \$id);
            if (\$targetKey === null) {
                return null;
            }

            \$row = \$this->l2CollectionCacheLoadTargetCachedRow(\$targetType, \$targetKey);
            if (\$row === null) {
                \$row = \$this->l2CollectionCacheLoadTargetRow(\$relationId, \$id);
            }
            if (!is_array(\$row)) {
                return null;
            }

            \$this->l2CollectionCacheStoreTargetCachedRow(\$targetType, \$targetKey, \$row);
            \$rows[] = \$row;
        }

        return \$rows;
    }

    /**
     * @param array<array<string, mixed>> \$params
     */
    private function l2CollectionCacheKey(string \$relationId, array \$params): string
    {
        return md5(\$relationId . "\\0" . serialize(\$params));
    }

    /**
     * @return array<array<string, mixed>>|null
     */
    private function l2CollectionCacheLoadRows(string \$relationId, string \$key): ?array
    {
        \$persister = \$this->l2CollectionCachePersister(\$relationId);
        if (\$persister === null) {
            return null;
        }

        try {
            \$entry = \$persister->load(\$key);
        } catch (\\Throwable) {
            return null;
        }

        \$rows = \$this->l2CollectionCacheReadEntryRows(\$relationId, \$key, \$entry);
        if (\$rows !== null) {
            return \$rows;
        }
        \$ids = \$this->l2CollectionCacheReadEntryIds(\$relationId, \$key, \$entry);
        if (\$ids !== null) {
            return \$this->l2CollectionCacheHydrateRows(\$relationId, \$ids);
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
        \$persister = \$this->l2CollectionCachePersister(\$relationId);
        if (\$persister === null) {
            return;
        }

        \$config = \$this->l2CollectionCacheEntryConfig(\$relationId);
        \$idColumns = is_array(\$config['idColumns'] ?? null) ? \$config['idColumns'] : [];
        \$targetType = is_string(\$config['targetType'] ?? null) ? \$config['targetType'] : '';
        foreach (\$rows as \$row) {
            if (!is_array(\$row)) {
                continue;
            }
            \$id = [];
            foreach (\$idColumns as \$column) {
                if (!is_string(\$column) || \$column === '') {
                    continue;
                }
                \$id[\$column] = \$row[\$column] ?? null;
            }
            \$targetKey = \$this->l2CollectionCacheTargetKey(\$idColumns, \$id);
            if (\$targetKey === null) {
                continue;
            }
            \$this->l2CollectionCacheStoreTargetCachedRow(\$targetType, \$targetKey, \$row);
        }

        \$lifetime = 0;
        try {
            \$lifetime = \$this->l2CacheFactory?->getRegionsConfiguration()->getLifetime(\$persister->getRegionName()) ?? 0;
        } catch (\\Throwable) {
            \$lifetime = 0;
        }

        try {
            \$persister->store(\$key, \$this->l2CollectionCacheBuildEntry(\$relationId, \$key, \$rows), \$lifetime);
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
        if ($idColumns === []) {
            return null;
        }

        if (count($idColumns) === 1 && !is_array($id)) {
            return ($id !== '' && $id !== 0) ? (string)$id : null;
        }
        if (!is_array($id)) {
            return null;
        }

        $parts = [];
        foreach ($idColumns as $column) {
            if (!is_string($column) || $column === '' || !array_key_exists($column, $id)) {
                return null;
            }
            $value = $id[$column];
            if ($value === null || $value === '' || $value === 0) {
                return null;
            }
            $parts[] = (string)$value;
        }

        return implode('|', $parts);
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
    /**
     * @return array<string, mixed>|null
     */
    private function l2CollectionCacheNormalizeParams(string $relationId, array $params): ?array
    {
        $config = $this->l2CollectionCacheEntryConfig($relationId);
        if ($config === null) {
            return null;
        }

        $paramOrder = is_array($config['paramOrder'] ?? null) ? $config['paramOrder'] : [];
        $normalized = [];
        foreach ($paramOrder as $param) {
            if (!is_string($param) || $param === '' || !array_key_exists($param, $params)) {
                return null;
            }
            $value = $params[$param];
            if ($value === null || $value === '' || $value === 0) {
                return null;
            }
            $normalized[$param] = $value;
        }

        return $normalized;
    }

    private function l2CollectionCacheNormalizeKey(string $relationId, array $params): ?string
    {
        $normalized = $this->l2CollectionCacheNormalizeParams($relationId, $params);
        if ($normalized === null) {
            return null;
        }

        return $this->l2CollectionCacheKey($relationId, $normalized);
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
        return $this->dataAccess->l2QueryCacheRegions();
    }

    /**
     * @param list<string>|null $regions
     */
    public function evictQueryRegions(?array $regions = null): void
    {
        $this->dataAccess->l2EvictQueryRegions($regions);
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
