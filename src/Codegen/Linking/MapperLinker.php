<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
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
            $this->linkDiscriminators($mapper);
            $statements = (new StatementLinker())->link($mapper);
        } finally {
            $mapper->seal();
        }

        $queries = (new RelationLinker())->link($mapper, $statements);
        $features = new MapperFeatures($mapper, $queries);
        $graph = new WriteGraph($mapper, $features->lookupWriteTargets);
        $symbols = new MapperSymbols($mapper, $graph->enabled, $features);
        return new LinkedMapping($mapper, $dialect, $features, $symbols, $graph, $statements, $queries);
    }

    private function linkDiscriminators(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            if (!$resultMap->hasDiscriminator()) {
                continue;
            }
            $baseId = $resultMap->getId();
            try {
                foreach ($resultMap->getDiscriminatorCases() as $value => $targetId) {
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
                    if ($targetRoot !== null && $targetRoot !== $baseId) {
                        throw new MappingException(
                            "resultMap '{$targetId}' is already used by discriminator '{$targetRoot}'"
                        );
                    }
                    $target->inheritIdentity($resultMap);
                }
            } catch (MappingException $error) {
                throw $error->inDefinition('resultMap', $baseId);
            }
        }
    }
}
