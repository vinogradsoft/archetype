<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Parser\MapperParseException;

/**
 * @internal One configuration for the registry, mapper and data access class.
 * @phpstan-import-type CollectionConfig from CollectionCacheReadPlan
 * @phpstan-type EntityConfig array{
 *     usage:string, region:string, idColumns:string[], discriminatorColumn:?string, versionColumn:?string
 * }
 */
final readonly class MapperCachePlan
{
    /** @var list<string> */
    public array $queryRegions;
    /** @var array<string, EntityConfig> */
    public array $entities;
    /** @var list<string> */
    public array $entityRegions;
    /** @var list<string> */
    public array $collectionRegions;
    public CollectionCachePlan $collections;
    public CollectionCacheReadPlan $collectionReads;

    public function __construct(MapperIr $mapper)
    {
        $this->queryRegions = $mapper->queryCacheRegions();
        $this->entities = $this->buildEntityCacheConfig($mapper);
        $this->collections = (new L2CollectionCachePlanner())->plan($mapper);
        $this->collectionReads = new CollectionCacheReadPlan($this->collections, array_keys($this->entities));
        $this->entityRegions = self::regions($this->entities);
        $this->collectionRegions = self::regions($this->collectionReads->config);
    }

    /**
     * @param array<string, EntityConfig|CollectionConfig> $config
     * @return list<string>
     */
    private static function regions(array $config): array
    {
        $regions = array_unique(array_column($config, 'region'));
        sort($regions, SORT_STRING);
        return $regions;
    }

    public function needsQueryCache(): bool
    {
        return $this->queryRegions !== [];
    }

    public function needsMapperCache(): bool
    {
        return $this->entities !== [] || $this->collectionRegions !== [];
    }

    public function enabled(): bool
    {
        return $this->needsMapperCache() || $this->needsQueryCache();
    }

    /** @return array<string, EntityConfig> */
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
                    throw new MapperParseException(
                        "Conflicting entity cache config for identity type '{$type}'."
                    );
                }
                if ($existing['idColumns'] !== $next['idColumns']) {
                    throw new MapperParseException(
                        "Conflicting entity cache id columns for identity type '{$type}'."
                    );
                }
                if (
                    $existing['discriminatorColumn'] !== null
                    && $next['discriminatorColumn'] !== null
                    && $existing['discriminatorColumn'] !== $next['discriminatorColumn']
                ) {
                    throw new MapperParseException(
                        "Conflicting entity cache discriminator columns for identity type '{$type}'."
                    );
                }
                if (
                    $existing['versionColumn'] !== null
                    && $next['versionColumn'] !== null
                    && $existing['versionColumn'] !== $next['versionColumn']
                ) {
                    throw new MapperParseException(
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

    private function resolveResultMapVersionColumn(MapperIr $mapper, ResultMapIr $resultMap): ?string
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
                throw new MapperParseException(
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
}
