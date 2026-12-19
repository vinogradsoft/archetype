<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Runtime\SqlClauses;
use Archetype\Database\SqlDialect;

/** @internal Match SELECT modifiers, result types and loading modes to the complete mapper. */
final class SelectContractValidator
{
    public function __construct(private readonly ?SqlDialect $dialect = null) {}

    public function validateDefinitions(MapperIr $mapper): void
    {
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
            $resultMap = $mapper->getResultMap($resultMapId)
                ?? throw new MappingException("Unknown resultMap id: {$resultMapId}");
            $columns = array_flip($mapper->resultMapColumns($resultMap));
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

    public function validateStatement(MapperIr $mapper, StatementIr $statement): void
    {
        $id = $statement->getResultMapId();
        $criteriaId = $statement->getCriteriaId();
        $projectionId = $statement->getProjectionId();
        $paginationId = $statement->getPaginationId();
        if ($criteriaId !== null) {
            $criteria = $mapper->getCriteria($criteriaId);
            if ($criteria === null) {
                throw new MappingException("Unknown criteria id: {$criteriaId}");
            }
            if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                throw new MappingException('criteria is only allowed for <select>');
            }
            if ($id === null) {
                throw new MappingException("criteria '{$criteriaId}' requires resultMap");
            }
            if ($criteria->getResultMapId() !== $id) {
                throw new MappingException("criteria '{$criteriaId}' must target resultMap '{$id}'");
            }
        }
        if ($projectionId !== null) {
            $projection = $mapper->getProjection($projectionId);
            if ($projection === null) {
                throw new MappingException("Unknown projection id: {$projectionId}");
            }
            if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                throw new MappingException('projection is only allowed for <select>');
            }
            $projectionMapId = $projection->getResultMapId();
            if ($projectionMapId !== null) {
                if ($id === null) {
                    throw new MappingException("projection '{$projectionId}' requires resultMap");
                }
                if ($projectionMapId !== $id) {
                    throw new MappingException("projection '{$projectionId}' must target resultMap '{$id}'");
                }
                if ($statement->getSelectResultType() !== null) {
                    throw new MappingException('projection with resultMap cannot be combined with resultType');
                }
            }
        }
        if ($paginationId !== null) {
            $pagination = $mapper->getPagination($paginationId);
            if ($pagination === null) {
                throw new MappingException("Unknown pagination id: {$paginationId}");
            }
            if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                throw new MappingException('pagination is only allowed for <select>');
            }
            if ($pagination->getMode() === PaginationIr::MODE_KEYSET && !$statement->isDynamic()) {
                try {
                    SqlClauses::assertKeysetSource($statement->getSql(), $this->dialect?->lexerMode() ?? 'portable');
                } catch (\RuntimeException $e) {
                    throw new MappingException("Select '{$statement->getId()}': " . $e->getMessage(), 0, $e);
                }
            }
        }
        if ($statement->getKind() === StatementIr::KIND_SELECT) {
            $this->validateResult($mapper, $statement);
        }
    }

    private function validateResult(MapperIr $mapper, StatementIr $statement): void
    {
        $id = $statement->getResultMapId();
        if ($id === null) {
            if ($statement->getSelectResultType() === null) {
                throw new MappingException(
                    "Select '{$statement->getId()}' requires a resultMap for objects or a resultType for scalar values and rows."
                );
            }
            return;
        }
        $resultMap = $mapper->getResultMap($id)
            ?? throw new MappingException("Unknown resultMap id: {$id}");
        if (!$resultMap->hasRelations()) {
            return;
        }
        if ($statement->getPaginationId() !== null && $mapper->hasJoinedCollection($resultMap->getId())) {
            throw new MappingException(
                "Select '{$statement->getId()}' cannot paginate a joined collection in resultMap '{$resultMap->getId()}'. "
                . 'Page the owners and load the collection with a separate select.'
            );
        }
        if ($statement->isStream()) {
            throw new MappingException(
                "stream select does not support relations in resultMap '{$resultMap->getId()}'"
            );
        }
        if ($statement->isReadOnly() || $statement->isNoIdentity()) {
            throw new MappingException(
                "readOnly/noIdentity select does not support relations in resultMap '{$resultMap->getId()}'"
            );
        }
    }
}
