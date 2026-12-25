<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Php\ClassPaths;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Php\MapperSymbols;
use Archetype\Codegen\Php\MethodTable;

/** @internal Check the classes and cache helpers introduced by the completed plans. */
final class OutputNameValidator
{
    /**
     * Only complete inputs have a concrete set of proxies and cache helpers.
     * @param array<string, LazyRelationPlan> $lazy
     */
    public function validate(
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
                try {
                    $paths->claim(GeneratedNames::psr0Path($class), $kind);
                } catch (MappingException $error) {
                    throw $error->inDefinition($kind, $definition->getId());
                }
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
            $methods->register("statement '{$statement->id}'", $statement->id);
        }
    }
}
