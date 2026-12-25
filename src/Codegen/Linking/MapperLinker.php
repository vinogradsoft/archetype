<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\Discriminator;
use Archetype\Codegen\Analysis\EmbeddedMapping;
use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Php\MapperSymbols;
use Archetype\Sql\SqlDialect;

/** @internal Takes ownership of the mapper, including on failure. */
final class MapperLinker
{
    public function link(MapperIr $mapper, ?SqlDialect $dialect = null): LinkedMapping
    {
        if ($mapper->isSealed()) {
            throw new \LogicException('Cannot link a sealed mapper.');
        }
        try {
            $discriminators = $this->linkDiscriminators($mapper);
            $policyColumns = [];
            foreach ([$mapper->getTenantColumn(), $mapper->getAuditCreatedByColumn(), $mapper->getAuditUpdatedByColumn()] as $column) {
                if ($column !== null) {
                    $policyColumns[MapColumns::policyKey($column)] = true;
                }
            }
            $results = $this->columns($mapper, $mapper->getResultMaps(), $policyColumns);
            $writes = $this->columns($mapper, $mapper->getWriteMaps(), $policyColumns);
            $statements = (new StatementLinker($results, $writes, $dialect))->link($mapper);
        } finally {
            $mapper->seal();
        }

        $queries = (new RelationLinker())->link($mapper, $statements);
        $lookups = (new PrimaryKeyLookupLinker($results, $queries))->link($mapper, $statements, $discriminators);
        $features = new MapperFeatures($mapper, $queries, $discriminators);
        $graph = new WriteGraph($mapper, $features->lookupWriteTargets, $discriminators);
        $symbols = new MapperSymbols($mapper, $graph, $features);
        return new LinkedMapping(
            $mapper, $dialect, $features, $symbols, $graph, $statements, $queries, $lookups, $discriminators, $results, $writes,
        );
    }

    /**
     * @template T of ResultMapIr|WriteMapIr
     * @param array<string, T> $maps
     * @param array<string, true> $policyColumns
     * @return array<string, MapColumns<T>>
     */
    private function columns(MapperIr $mapper, array $maps, array $policyColumns): array
    {
        $columns = [];
        foreach ($maps as $id => $map) {
            $embedded = [];
            foreach ($map->getEmbeddables() as $ref) {
                $property = $ref->getProperty();
                $target = $mapper->getEmbeddableMap($ref->getMapId());
                if ($target === null) {
                    $kind = $map instanceof ResultMapIr ? 'resultMap' : 'writeMap';
                    throw (new MappingException(
                        "Unknown embeddableMap id: {$ref->getMapId()} in {$kind} '{$id}.{$property}'"
                    ))->inDefinition($kind, $id, property: $property);
                }
                $embedded[$property] = new EmbeddedMapping($ref, $target);
            }
            $columns[$id] = new MapColumns($map, $embedded, $policyColumns);
        }
        return $columns;
    }

    /** @return array<string, Discriminator> */
    private function linkDiscriminators(MapperIr $mapper): array
    {
        $discriminators = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            $column = $resultMap->getDiscriminatorColumn();
            if ($column === null) {
                continue;
            }
            $baseId = $resultMap->getId();
            $cases = $targets = [];
            try {
                foreach ($resultMap->getDiscriminatorCases() as $value => $targetId) {
                    $targets[$targetId] ??= $this->linkTarget($mapper, $resultMap, $value, $targetId);
                    $cases[$value] = $targets[$targetId];
                }
            } catch (MappingException $error) {
                throw $error->inDefinition('resultMap', $baseId);
            }
            $discriminators[$baseId] = new Discriminator(
                $resultMap, $column, $resultMap->getDiscriminatorDefault() === ResultMapIr::DISCRIMINATOR_DEFAULT_BASE,
                $cases, $targets,
            );
        }
        return $discriminators;
    }

    private function linkTarget(MapperIr $mapper, ResultMapIr $base, int|string $value, string $targetId): ResultMapIr
    {
        $target = $mapper->getResultMap($targetId);
        if ($target === null) {
            throw new MappingException(
                "discriminator case '{$value}' references unknown resultMap '{$targetId}'"
            );
        }
        if ($target->hasDiscriminator()) {
            throw new MappingException(
                "Nested discriminator is not supported: resultMap '{$targetId}'"
            );
        }
        $targetRoot = $target->getDiscriminatorRootId();
        if ($targetRoot !== null && $targetRoot !== $base->getId()) {
            throw new MappingException(
                "resultMap '{$targetId}' is already used by discriminator '{$targetRoot}'"
            );
        }
        $target->inheritIdentity($base);
        return $target;
    }
}
