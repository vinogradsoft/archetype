<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\MappingException;

/**
 * @internal One configuration for the registry, mapper and data access class.
 * @phpstan-import-type CollectionConfig from CollectionCacheReadPlan
 * @phpstan-type Projection array{signature:string, required:array<string,true>}
 * @phpstan-type EntityConfig array{
 *     usage:string, region:string, idColumns:string[], discriminatorColumn:?string, versionColumn:?string,
 *     projections:array<string, Projection>
 * }
 */
final readonly class MapperCachePlan
{
    /** @var array<string, EntityConfig> */
    public array $entities;
    /** @var list<string> */
    public array $entityRegions;
    /** @var list<string> */
    public array $collectionRegions;
    /** @var list<string> */
    public array $queryRegions;
    public CollectionCacheReadPlan $collectionReads;
    /** @var array<string, array<string, true>> Relations needing region eviction by write side. */
    public array $evictCollectionRegions;

    public function __construct(LinkedMapping $linked, CollectionCachePlan $collections)
    {
        $this->queryRegions = $linked->features->queryRegions;
        $this->entities = $this->buildEntityCacheConfig($linked, $collections);
        $this->collectionReads = new CollectionCacheReadPlan($collections, $this->entities);
        $this->entityRegions = self::regions($this->entities);
        $this->collectionRegions = self::regions($this->collectionReads->config);
        $regions = [];
        foreach ($collections->relations as $id => $relation) {
            // An owner edit changes its own lookup. A member write can affect other
            // addresses too, unless SQL and storage guarantee a single matching tuple.
            $types = $relation['paramTypes'];
            $unknown = count($types) !== count($relation['paramOrder']);
            if ($relation['targetKeyColumns'] === null || $unknown || array_diff($types, ['int', 'string']) !== []) {
                $regions[CrudSide::OWNER->value][$id] = true;
            }
            if (!$relation['exactInteger'] || $unknown) {
                $regions[CrudSide::TARGET->value][$id] = true;
            }
        }
        $this->evictCollectionRegions = $regions;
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
    private function buildEntityCacheConfig(LinkedMapping $linked, CollectionCachePlan $collections): array
    {
        $mapper = $linked->mapper;
        $sources = [];
        foreach ($collections->relations as $relation) {
            $sources[$relation['targetMapId']][$relation['targetSource']] = true;
        }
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
            $rootId = $resultMap->getDiscriminatorRootId() ?? $resultMap->getId();
            $versionColumn = $this->resolveResultMapVersionColumn($mapper, $resultMap);
            $mapId = $resultMap->getId();

            $next = [
                'usage' => $usage,
                'region' => $region,
                'idColumns' => $idColumns,
                'discriminatorColumn' => $linked->discriminators[$rootId]->column ?? null,
                'versionColumn' => $versionColumn,
                'projections' => self::projections($linked, $resultMap, $sources[$mapId] ?? []),
            ];
            $existing = $config[$type] ?? null;
            if ($existing !== null) {
                if ($existing['usage'] !== $next['usage'] || $existing['region'] !== $next['region']) {
                    throw new MappingException(
                        "Conflicting entity cache config for identity type '{$type}'."
                    );
                }
                if ($existing['idColumns'] !== $next['idColumns']) {
                    throw new MappingException(
                        "Conflicting entity cache id columns for identity type '{$type}'."
                    );
                }
                if (
                    $existing['discriminatorColumn'] !== null
                    && $next['discriminatorColumn'] !== null
                    && $existing['discriminatorColumn'] !== $next['discriminatorColumn']
                ) {
                    throw new MappingException(
                        "Conflicting entity cache discriminator columns for identity type '{$type}'."
                    );
                }
                if (
                    $existing['versionColumn'] !== null
                    && $next['versionColumn'] !== null
                    && $existing['versionColumn'] !== $next['versionColumn']
                ) {
                    throw new MappingException(
                        "Conflicting entity cache version columns for identity type '{$type}'."
                    );
                }

                $config[$type] = [
                    'usage' => $existing['usage'],
                    'region' => $existing['region'],
                    'idColumns' => $existing['idColumns'],
                    'discriminatorColumn' => $existing['discriminatorColumn'] ?? $next['discriminatorColumn'],
                    'versionColumn' => $existing['versionColumn'] ?? $next['versionColumn'],
                    'projections' => $existing['projections'] + $next['projections'],
                ];
                continue;
            }

            $config[$type] = $next;
        }
        return $config;
    }

    /**
     * Keep a single eviction key for all readers of an ID. Check the source on the stored row.
     * @param array<string, true> $sources Collection row sources for this map.
     * @return array<string, Projection>
     */
    private static function projections(LinkedMapping $linked, ResultMapIr $map, array $sources): array
    {
        $mapId = $map->getId();
        $lookup = $linked->lookups[$mapId] ?? null;
        if ($lookup !== null) {
            $sources[$lookup->statementId] = true;
        }
        if ($sources === []) {
            return [];
        }
        $required = $lookup->required ?? MapColumns::rowNames(
            $map, $linked->discriminators[$mapId] ?? null, $linked->resultColumns, $linked->queries,
        );
        $projections = [];
        foreach ($sources as $id => $_) {
            $source = $linked->statements[$id]->statement;
            $projections[$id] = [
                'signature' => hash('sha256', serialize([
                    $linked->symbols->mapper, $mapId, $id, $source->client, $source->profile,
                    $source->sql, $source->sqlNodes, $required,
                ])),
                'required' => array_fill_keys($required, true),
            ];
        }
        return $projections;
    }

    private function resolveResultMapVersionColumn(MapperIr $mapper, ResultMapIr $resultMap): ?string
    {
        $versionProperty = null;
        foreach ($resultMap->getUpdateIds() as $statementId) {
            $statement = $mapper->getStatement($statementId);
            if ($statement === null || !$statement->update?->optimisticLock) {
                continue;
            }
            $candidate = $statement->update->versionProperty;
            if ($candidate === null) {
                continue;
            }
            if ($versionProperty !== null && $versionProperty !== $candidate) {
                throw new MappingException(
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
