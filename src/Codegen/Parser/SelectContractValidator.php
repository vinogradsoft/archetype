<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Dialect\SqlDialect;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;

/** @internal Match SELECT modifiers, result types and loading modes to the complete mapper. */
final class SelectContractValidator
{
    public function __construct(private readonly ?SqlDialect $dialect = null) {}

    public function validateDefinitions(MapperIr $mapper): void
    {
        foreach ($mapper->getCriteriaList() as $criteria) {
            $resultMapId = $criteria->getResultMapId();
            if ($mapper->getResultMap($resultMapId) === null) {
                throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
            }
        }

        foreach ($mapper->getProjectionList() as $projection) {
            $resultMapId = $projection->getResultMapId();
            if ($resultMapId === null) {
                continue;
            }
            $resultMap = $mapper->getResultMap($resultMapId)
                ?? throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
            $columns = array_flip($mapper->resultMapColumns($resultMap));
            foreach ($projection->getFields() as $field) {
                $alias = $field->getName();
                if (!isset($columns[$alias])) {
                    throw new MapperParseException(
                        "projection '{$projection->getId()}' field '{$alias}' not mapped in resultMap '{$resultMapId}'"
                    );
                }
            }
            foreach ($projection->getAggregates() as $aggregate) {
                $alias = $aggregate->getName();
                if (!isset($columns[$alias])) {
                    throw new MapperParseException(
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
                throw new MapperParseException("Unknown criteria id: {$criteriaId}");
            }
            if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                throw new MapperParseException('criteria is only allowed for <select>');
            }
            if ($id === null) {
                throw new MapperParseException("criteria '{$criteriaId}' requires resultMap");
            }
            if ($criteria->getResultMapId() !== $id) {
                throw new MapperParseException("criteria '{$criteriaId}' must target resultMap '{$id}'");
            }
        }
        if ($projectionId !== null) {
            $projection = $mapper->getProjection($projectionId);
            if ($projection === null) {
                throw new MapperParseException("Unknown projection id: {$projectionId}");
            }
            if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                throw new MapperParseException('projection is only allowed for <select>');
            }
            $projectionMapId = $projection->getResultMapId();
            if ($projectionMapId !== null) {
                if ($id === null) {
                    throw new MapperParseException("projection '{$projectionId}' requires resultMap");
                }
                if ($projectionMapId !== $id) {
                    throw new MapperParseException("projection '{$projectionId}' must target resultMap '{$id}'");
                }
                if ($statement->getSelectResultType() !== null) {
                    throw new MapperParseException('projection with resultMap cannot be combined with resultType');
                }
            }
        }
        if ($paginationId !== null) {
            $pagination = $mapper->getPagination($paginationId);
            if ($pagination === null) {
                throw new MapperParseException("Unknown pagination id: {$paginationId}");
            }
            if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                throw new MapperParseException('pagination is only allowed for <select>');
            }
            if ($pagination->getMode() === PaginationIr::MODE_KEYSET && !$statement->isDynamic()) {
                try {
                    SqlHelper::assertKeysetSource($statement->getSql(), $this->dialect?->lexerMode() ?? 'portable');
                } catch (\RuntimeException $e) {
                    throw new MapperParseException("Select '{$statement->getId()}': " . $e->getMessage(), 0, $e);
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
                throw new MapperParseException(
                    "Select '{$statement->getId()}' requires a resultMap for objects or a resultType for scalar values and rows."
                );
            }
            return;
        }
        $resultMap = $mapper->getResultMap($id)
            ?? throw new MapperParseException("Unknown resultMap id: {$id}");
        if (!$resultMap->hasRelations()) {
            return;
        }
        if ($statement->getPaginationId() !== null && $mapper->hasJoinedCollection($resultMap->getId())) {
            throw new MapperParseException(
                "Select '{$statement->getId()}' cannot paginate a joined collection in resultMap '{$resultMap->getId()}'. "
                . 'Page the owners and load the collection with a separate select.'
            );
        }
        if ($statement->isStream()) {
            throw new MapperParseException(
                "stream select does not support relations in resultMap '{$resultMap->getId()}'"
            );
        }
        if ($statement->isReadOnly() || $statement->isNoIdentity()) {
            throw new MapperParseException(
                "readOnly/noIdentity select does not support relations in resultMap '{$resultMap->getId()}'"
            );
        }
    }
}
