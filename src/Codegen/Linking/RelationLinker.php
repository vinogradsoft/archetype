<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingException;

/** @internal Resolve secondary selects and map owner columns in the selected method's argument order. */
final class RelationLinker
{
    /** @return array<string, RelationQuery> */
    public function link(MapperIr $mapper): array
    {
        $queries = [];
        foreach ($mapper->getResultMaps() as $parent) {
            foreach ([...$parent->getAssociations(), ...$parent->getCollections()] as $relation) {
                try {
                    if ($relation->getSelectId() === null) {
                        if ($relation->isLazy()) {
                            throw new MappingException("lazy relation '{$relation->getProperty()}' requires select");
                        }
                        continue;
                    }
                    $queries[RelationQuery::key($parent, $relation)] = $this->resolve($mapper, $parent, $relation);
                } catch (MappingException $error) {
                    throw $error->inDefinition('resultMap', $parent->getId(), property: $relation->getProperty());
                }
            }
        }
        return $queries;
    }

    private function resolve(MapperIr $mapper, ResultMapIr $parent, RelationMapIr $relation): RelationQuery
    {
        $id = $relation->getSelectId();
        $property = $relation->getProperty();
        $statement = $mapper->getStatement($id)
            ?? throw new MappingException("Unknown select statement for relation '{$property}': {$id}");
        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
            throw new MappingException("Relation select '{$id}' must reference a <select> statement");
        }
        $params = $statement->getParamOrder();
        $mapping = $relation->getSelectParamMap();
        if ($mapping === null) {
            if (count($params) !== 1 || $relation->getSelectColumn() === null) {
                throw new MappingException("Relation select '{$id}' must have exactly one parameter");
            }
            $columns = [$params[0] => $relation->getSelectColumn()];
        } else {
            if (count($params) !== count($mapping)) {
                throw new MappingException("Relation select '{$id}' parameter mapping does not match select parameters");
            }
            foreach (array_keys($mapping) as $name) {
                if (!in_array($name, $params, true)) {
                    throw new MappingException("Relation select '{$id}' parameter mapping references unknown param '{$name}'");
                }
            }
            $columns = [];
            foreach ($params as $name) {
                $columns[$name] = $mapping[$name];
            }
        }
        $batch = null;
        if ($relation->isSelectBatch()) {
            $batchId = $relation->getSelectBatchId() ?? $id;
            $batch = $mapper->getStatement($batchId)
                ?? throw new MappingException("Unknown batch select statement for relation '{$property}': {$batchId}");
            if ($batch->getKind() !== StatementIr::KIND_SELECT) {
                throw new MappingException("Relation batch select '{$batchId}' must reference a <select> statement");
            }
        }
        $mapId = ($batch ?? $statement)->getResultMapId();
        $target = $mapId === null ? null : $mapper->getResultMap($mapId)
            ?? throw new MappingException("Unknown resultMap id: {$mapId}");
        return new RelationQuery($parent, $relation, $statement, $batch, $target, $columns);
    }
}
