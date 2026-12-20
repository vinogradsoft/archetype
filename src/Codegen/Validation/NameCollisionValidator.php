<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Php\ClassPaths;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Php\MapperSymbols;
use Archetype\Codegen\Planning\LazyRelationPlan;
use Archetype\Codegen\Planning\MapperCachePlan;
use Archetype\Codegen\Planning\WriteGraphPlan;

final class NameCollisionValidator
{
    private const array RESERVED_VARIABLES = [
        'this', 'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV',
    ];

    public function validate(
        MapperIr $mapper,
        WriteGraphPlan $graph,
        MapperSymbols $symbols,
        MapperFeatures $features,
    ): void {
        $access = new MethodTable('data-access');
        $access->register('data-access infrastructure', '__construct');
        if ($features->queryRegions !== []) {
            $access->register('data-access infrastructure', 'queryCache');
        }
        if ($symbols->transactionAccess) {
            $access->register('data-access infrastructure', 'transactionExecutor');
        }
        $methods = new MethodTable('mapper');
        $methods->register('mapper infrastructure', '__construct');
        foreach ($symbols->interfaces as $interface) {
            $methods->register($interface, ...get_class_methods($interface));
        }
        if ($graph->invalidatesLookups) {
            $methods->register('mapper infrastructure', 'invalidateLookups');
        }

        foreach ($mapper->getStatements() as $statement) {
            $id = $statement->getId();
            $variables = $statement->getBindNames();
            if ($mapper->getInterface() === null) {
                $variables = [...$variables, ...$statement->getParamOrder()];
            }
            foreach ($variables as $name) {
                if (in_array($name, self::RESERVED_VARIABLES, true)) {
                    throw new MappingException("Reserved PHP variable '{$name}' in statement '{$id}'");
                }
            }
            $access->register("statement '{$id}'", $id);
            $selectKey = $statement->getSelectKey();
            if ($selectKey !== null && $selectKey->getKeyFromParam() === null && $selectKey->getSql() !== '') {
                $access->register("selectKey helper for statement '{$id}'", GeneratedNames::selectKey($id));
            }
            $methods->register("statement '{$id}'", $id);
            if (isset($graph->dmlHelpers[$id])) {
                $methods->register("statement execution helper for statement '{$id}'", $graph->dmlHelpers[$id]);
            }
        }
        foreach (array_keys($features->relationRowSelects) as $id) {
            $methods->register("relation row hydrator for statement '{$id}'", GeneratedNames::relationHydrator($id));
        }
        $this->validateMapMethods($methods, $mapper, $graph, $symbols);
        $this->validateQueryMethods($mapper);
    }

    /**
     * Only complete inputs have a concrete set of proxies and cache helpers.
     * @param array<string, LazyRelationPlan> $lazy
     */
    public function validateOutput(
        MapperIr $mapper,
        MapperSymbols $symbols,
        array $lazy,
        MapperCachePlan $cache,
    ): void {
        $paths = new ClassPaths();
        foreach ([$symbols->mapper, $symbols->dataAccess, $symbols->objectConstructor, $symbols->registry] as $class) {
            $paths->claim(GeneratedNames::psr0Path($class), 'mapper ' . $symbols->mapper);
        }
        if ($symbols->repository !== null) {
            $paths->claim(GeneratedNames::psr0Path($symbols->repository), 'repository');
        }
        foreach ([
            'criteria' => $mapper->getCriteriaList(),
            'projection' => $mapper->getProjectionList(),
            'pagination' => $mapper->getPaginationList(),
        ] as $kind => $definitions) {
            foreach ($definitions as $definition) {
                $class = GeneratedNames::queryClass($mapper->getNamespace(), $definition->getId());
                $paths->claim(GeneratedNames::psr0Path($class), $kind);
            }
        }
        foreach ($lazy as $proxy) {
            $paths->claim(GeneratedNames::psr0Path($proxy->proxyClass), 'lazy relation');
        }
        $paths->checkMappedTypes([$symbols->mapper => $mapper]);
        if ($cache->needsMapperCache()) {
            $this->validateCacheHelpers($mapper, $cache);
        }
    }

    private function validateCacheHelpers(MapperIr $mapper, MapperCachePlan $cache): void
    {
        $methods = new MethodTable('mapper');
        if ($cache->entities !== []) {
            $methods->register(
                'entity cache', 'l2EntityCacheNormalizeKey', 'l2EntityCachePersister', 'l2EntityCacheEvict',
                'l2EntityCacheEvictTypeRegion', 'l2EntityCacheEvictAllRegions', 'l2EntityCacheBuildEntry',
                'l2EntityCacheReadEntryRow', 'l2EntityCacheLoadRow', 'l2EntityCacheStoreRow',
            );
        }
        if ($cache->collectionRegions !== []) {
            $methods->register(
                'collection cache', 'l2CollectionCacheNormalizeKey', 'l2CollectionCachePersister', 'l2CollectionCacheEvict',
                'l2CollectionCacheEvictRelationRegion', 'l2CollectionCacheEvictAllRegions', 'l2CollectionCacheReadEntryIds',
                'l2CollectionCacheKey', 'l2CollectionCacheReadPersister', 'l2CollectionCacheLoadRows', 'l2CollectionCacheStoreRows',
            );
            if ($cache->collectionReads->lookups !== []) {
                $methods->register('collection cache', 'l2CollectionCacheLoadTargetRow');
            }
            if ($cache->collectionReads->canHydrate()) {
                $methods->register('collection cache', 'l2CollectionCacheHydrateRows');
            }
        }
        foreach ($mapper->getStatements() as $statement) {
            $methods->register("statement '{$statement->getId()}'", $statement->getId());
        }
    }

    private function validateMapMethods(
        MethodTable $methods,
        MapperIr $mapper,
        WriteGraphPlan $graph,
        MapperSymbols $symbols,
    ): void {
        $constructor = new MethodTable('object-constructor');
        foreach ($mapper->getEmbeddableMaps() as $map) {
            $constructor->register("embeddableMap '{$map->getId()}'", GeneratedNames::embeddableBuilder($map->getType()));
        }
        foreach ($mapper->getResultMaps() as $map) {
            $id = $map->getId();
            $names = $symbols->methods($map);
            $mode = $map->getConstructorMode() ?? $mapper->getConstructorMode() ?? 'none';
            $constructor->register(
                "resultMap '{$id}'", $names->build, $names->hydrate, $names->hydrator,
                $mode === 'none' ? $names->ref : $names->builder,
            );
            foreach ([...$map->getAssociations(), ...$map->getCollections()] as $relation) {
                if ($relation->isLazy()) {
                    $property = $relation->getProperty();
                    $methods->register("lazy loader for relation '{$id}.{$property}'", GeneratedNames::lazyLoader($property));
                }
            }
            if ($map->getIdColumns() !== []) {
                $methods->register("identity-map method for resultMap '{$id}'", $names->attach, $names->merge);
            }
            $origin = "write-graph method for resultMap '{$id}'";
            if ($map->getInsertIds() !== []) {
                $methods->register($origin, $names->insertGraph);
            }
            if ($map->getUpdateIds() !== [] || isset($graph->relationUpdates[$id])) {
                $methods->register($origin, $names->updateGraph);
            }
            if (isset($graph->partialRelationUpdates[$id])) {
                $methods->register($origin, $names->updateGraphFields);
            }
            if ($map->getUpdateIds() !== []) {
                $methods->register(
                    $origin, $names->updateSelf, $names->updateFields, $names->supportsUpdateFields, $names->updateFieldsAllowlist,
                );
            }
            $methods->register($origin, $names->persistMissingId, $names->snapshot);
            if ($map->getDeleteIds() !== []) {
                $methods->register($origin, $names->deleteGraph);
            }
            foreach ($graph->orphanOwners[$id] ?? [] as $relation) {
                $property = $relation->getProperty();
                $methods->register(
                    "write-graph orphanRemovalByOwner method for relation '{$id}.{$property}'",
                    GeneratedNames::orphanRemoval($map->getType(), $property, byOwner: true),
                );
            }
            foreach ($graph->orphanItems[$id] ?? [] as $relation) {
                $property = $relation->getProperty();
                $methods->register(
                    "write-graph orphanRemoval method for relation '{$id}.{$property}'",
                    GeneratedNames::orphanRemoval($map->getType(), $property),
                );
            }
        }
    }

    private function validateQueryMethods(MapperIr $mapper): void
    {
        foreach ($mapper->getCriteriaList() as $criteria) {
            $origin = "criteria '{$criteria->getId()}'";
            $methods = new MethodTable('criteria');
            foreach ($criteria->getFields() as $field) {
                $name = $field->getName();
                foreach ($field->getOps() as $op) {
                    $methods->register("{$origin} field '{$name}' op '{$op}'", GeneratedNames::criteria($name, $op));
                }
            }
            foreach ($criteria->getSorts() as $sort) {
                $name = $sort->getName();
                foreach (['ASC', 'DESC'] as $direction) {
                    $methods->register("{$origin} sort '{$name}' ({$direction})", GeneratedNames::sort($name, $direction));
                }
            }
        }
        foreach ($mapper->getProjectionList() as $projection) {
            $origin = "projection '{$projection->getId()}'";
            $methods = new MethodTable('projection');
            foreach ($projection->getFields() as $field) {
                $name = $field->getName();
                $methods->register("{$origin} field '{$name}'", GeneratedNames::projection('select', $name), GeneratedNames::projection('groupBy', $name));
            }
            foreach ($projection->getAggregates() as $aggregate) {
                $name = $aggregate->getName();
                $methods->register("{$origin} aggregate '{$name}'", GeneratedNames::projection('select', $name));
            }
        }
        foreach ($mapper->getPaginationList() as $pagination) {
            if ($pagination->getMode() !== PaginationIr::MODE_KEYSET) {
                continue;
            }
            $origin = "pagination '{$pagination->getId()}'";
            $methods = new MethodTable('pagination');
            $methods->register($origin, 'after');
            foreach ($pagination->getFields() as $field) {
                $name = $field->getName();
                $methods->register("{$origin} field '{$name}' cursor method", GeneratedNames::cursor($name));
            }
        }
    }
}
