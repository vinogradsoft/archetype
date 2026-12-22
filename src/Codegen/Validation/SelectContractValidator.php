<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\MapperFeatures;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\Linking\LinkedStatement;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDialect;

/** @internal Match SELECT modifiers, result types and loading modes to the complete mapper. */
final class SelectContractValidator
{
    public function __construct(private readonly ?SqlDialect $dialect = null) {}

    public function validateDefinitions(LinkedMapping $linked): void
    {
        $mapper = $linked->mapper;
        foreach ($mapper->getCriteriaList() as $criteria) {
            $resultMapId = $criteria->getResultMapId();
            if ($mapper->getResultMap($resultMapId) === null) {
                throw new MappingException("Unknown resultMap id: {$resultMapId}");
            }
        }

        foreach ($mapper->getProjectionList() as $projection) {
            $resultMapId = $projection->getResultMapId();
            if ($resultMapId === null) {
                continue;
            }
            $columns = $linked->resultColumns[$resultMapId]->properties
                ?? throw new MappingException("Unknown resultMap id: {$resultMapId}");
            foreach ($projection->getFields() as $field) {
                $alias = $field->getName();
                if (!isset($columns[$alias])) {
                    throw new MappingException(
                        "projection '{$projection->getId()}' field '{$alias}' not mapped in resultMap '{$resultMapId}'"
                    );
                }
            }
            foreach ($projection->getAggregates() as $aggregate) {
                $alias = $aggregate->getName();
                if (!isset($columns[$alias])) {
                    throw new MappingException(
                        "projection '{$projection->getId()}' aggregate '{$alias}' not mapped in resultMap '{$resultMapId}'"
                    );
                }
            }
        }
    }

    public function validateStatement(MapperFeatures $features, LinkedStatement $linked): void
    {
        $statement = $linked->statement;
        $id = $statement->resultMapId;
        $criteria = $linked->criteria;
        if ($criteria !== null) {
            $criteriaId = $criteria->getId();
            if ($id === null) {
                throw new MappingException("criteria '{$criteriaId}' requires resultMap");
            }
            if ($criteria->getResultMapId() !== $id) {
                throw new MappingException("criteria '{$criteriaId}' must target resultMap '{$id}'");
            }
        }
        $projection = $linked->projection;
        if ($projection !== null) {
            $projectionId = $projection->getId();
            $projectionMapId = $projection->getResultMapId();
            if ($projectionMapId !== null) {
                if ($id === null) {
                    throw new MappingException("projection '{$projectionId}' requires resultMap");
                }
                if ($projectionMapId !== $id) {
                    throw new MappingException("projection '{$projectionId}' must target resultMap '{$id}'");
                }
            }
        }
        $pagination = $linked->pagination;
        if ($pagination?->getMode() === PaginationIr::MODE_KEYSET && !$statement->isDynamic()) {
            try {
                SqlClauses::assertKeysetSource($statement->sql, $this->dialect?->lexerMode() ?? 'portable');
            } catch (\RuntimeException $e) {
                throw new MappingException("Select '{$statement->id}': " . $e->getMessage(), 0, $e);
            }
        }
        $this->validateResult($features, $linked);
    }

    private function validateResult(MapperFeatures $features, LinkedStatement $linked): void
    {
        $statement = $linked->statement;
        $options = $statement->select;
        $resultMap = $linked->resultMap;
        if ($resultMap === null) {
            if ($options->resultType === null) {
                throw new MappingException(
                    "Select '{$statement->id}' requires a resultMap for objects or a resultType for scalar values and rows."
                );
            }
            return;
        }
        if (!isset($features->relationMaps[$resultMap->getId()])) {
            return;
        }
        if ($linked->pagination !== null && !$features->canPage($resultMap->getId())) {
            throw new MappingException(
                "Select '{$statement->id}' cannot paginate a joined collection in resultMap '{$resultMap->getId()}'. "
                . 'Page the owners and load the collection with a separate select.'
            );
        }
        if ($options->stream) {
            throw new MappingException(
                "stream select does not support relations in resultMap '{$resultMap->getId()}'"
            );
        }
        if ($options->readOnly || $options->noIdentity) {
            throw new MappingException(
                "readOnly/noIdentity select does not support relations in resultMap '{$resultMap->getId()}'"
            );
        }
    }
}
