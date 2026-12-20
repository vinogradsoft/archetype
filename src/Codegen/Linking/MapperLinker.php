<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\Discriminator;
use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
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
            $statements = (new StatementLinker($discriminators))->link($mapper);
        } finally {
            $mapper->seal();
        }

        $queries = (new RelationLinker())->link($mapper, $statements);
        $features = new MapperFeatures($mapper, $queries);
        $graph = new WriteGraph($mapper, $features->lookupWriteTargets, $discriminators);
        $symbols = new MapperSymbols($mapper, $graph->enabled, $features);
        return new LinkedMapping($mapper, $dialect, $features, $symbols, $graph, $statements, $queries, $discriminators);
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
