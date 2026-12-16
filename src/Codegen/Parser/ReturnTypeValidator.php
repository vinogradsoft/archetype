<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;

final class ReturnTypeValidator
{
    use MapperParserHelpers;

    public function validate(MapperIr $mapper): void
    {
        $this->validateReturnTypes($mapper);
    }

    private function validateReturnTypes(MapperIr $mapper): void
    {
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() === StatementIr::KIND_SELECT) {
                $this->validateSelectReturnType($mapper, $statement);
                continue;
            }
            if ($statement->getKind() === StatementIr::KIND_INSERT && $statement->getReturning() === '*') {
                if ($statement->getResultMapId() !== null) {
                    $this->validateInsertReturningObjectType($mapper, $statement);
                } else {
                    $this->validateInsertReturningRawType($statement);
                }
            } else {
                $this->validateDmlReturnType($statement);
            }
            $this->validateInsertReturningScalar($statement);
        }
        $this->validateSelectKeys($mapper);
        $this->validateGeneratedIds($mapper);
    }

    private function validateGeneratedIds(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $map) {
            $id = $map->getInsertId();
            if ($id === null || $map->getIdStrategy() !== ResultMapIr::ID_STRATEGY_GENERATED) {
                continue;
            }
            $insert = $mapper->getStatement($id);
            if ($insert === null || $insert->requiresLastInsertId() || $insert->getSelectKey() !== null) {
                continue;
            }
            if ($insert->getReturning() !== null && $insert->getReturning() !== '*') {
                continue;
            }
            if ($insert->getAssignToParam() !== null && $insert->getResultMapId() === $map->getId()) {
                continue;
            }
            throw new MapperParseException(
                "Insert '{$id}' must provide the generated id for resultMap '{$map->getId()}' through a scalar key or assignToParam"
            );
        }
    }

    private function validateSelectReturnType(MapperIr $mapper, StatementIr $statement): void
    {
        $type = $statement->getReturnType() ?? 'mixed';
        $kind = $statement->getKind();
        $selectResultType = $statement->getSelectResultType();

        if ($statement->isStream() && $type !== 'iterable' && $type !== 'mixed') {
            throw new MapperParseException(
                "stream select requires return type 'iterable' (or 'mixed'): {$statement->getId()}"
            );
        }

        if (in_array($type, ['self', 'static', 'parent'], true)) {
            throw new MapperParseException("Unsupported return type '{$type}' for {$kind}");
        }

        if ($selectResultType !== null) {
            if (!in_array($selectResultType, ['int', 'float', 'string', 'bool', 'array'], true)) {
                throw new MapperParseException(
                    "Unsupported select resultType: {$selectResultType} in '{$statement->getId()}'. "
                    . 'Use int, float, string, bool or array. Map objects with a resultMap.'
                );
            }

            if ($selectResultType === 'array') {
                if ($type === 'mixed') {
                    trigger_error(
                        "Return type 'mixed' for select is allowed but not recommended: {$statement->getId()}",
                        E_USER_WARNING
                    );
                    return;
                }
                if ($type === 'array' || $type === 'iterable') {
                    return;
                }
                throw new MapperParseException("Unsupported return type for select resultType: {$type}");
            }

            if ($type === 'mixed') {
                trigger_error(
                    "Return type 'mixed' for select is allowed but not recommended: {$statement->getId()}",
                    E_USER_WARNING
                );
                return;
            }

            if ($type === 'array' || $type === 'iterable') {
                return;
            }

            if (!$this->isBuiltinType($type) || $type === 'null' || $type === 'void') {
                throw new MapperParseException("Unsupported return type for select resultType: {$type}");
            }

            if ($type !== $selectResultType) {
                throw new MapperParseException(
                    "Select resultType '{$selectResultType}' does not match return type '{$type}'"
                );
            }
            return;
        }

        if ($type === 'mixed') {
            trigger_error(
                "Return type 'mixed' for select is allowed but not recommended: {$statement->getId()}",
                E_USER_WARNING
            );
            return;
        }

        if ($type === 'array' || $type === 'iterable') {
            return;
        }

        if ($this->isBuiltinType($type)) {
            throw new MapperParseException("Unsupported return type for select: {$type}");
        }

        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            throw new MapperParseException('Select without resultMap is not allowed');
        }

        $resultMap = $mapper->getResultMap($resultMapId);
        if ($resultMap === null) {
            throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
        }

        $expected = $this->normalizeClassName($resultMap->getType());
        $actual = $this->normalizeClassName($type);
        if ($expected !== $actual) {
            throw new MapperParseException(
                "Select return type '{$type}' does not match resultMap type '{$resultMap->getType()}'"
            );
        }
    }

    private function validateDmlReturnType(StatementIr $statement): void
    {
        $type = $statement->getReturnType() ?? 'mixed';
        $kind = $statement->getKind();
        if ($statement->requiresLastInsertId() && SqlHelper::hasConflictUpdate($statement->getSql())) {
            throw new MapperParseException(
                "Insert '{$statement->getId()}' uses ON CONFLICT DO UPDATE. Specify returning to retrieve the affected key."
            );
        }

        if (in_array($type, ['self', 'static', 'parent'], true)) {
            throw new MapperParseException("Unsupported return type '{$type}' for {$kind}");
        }

        if ($type === 'mixed' || $type === 'void' || $type === 'bool') {
            return;
        }

        if ($kind === StatementIr::KIND_INSERT) {
            if (in_array($type, ['int', 'string'], true)) {
                return;
            }
            throw new MapperParseException("Unsupported return type for insert: {$type}");
        }

        if (in_array($type, ['int'], true)) {
            return;
        }

        throw new MapperParseException("Unsupported return type for {$kind}: {$type}");
    }

    private function validateSelectKeys(MapperIr $mapper): void
    {
        foreach ($mapper->getStatements() as $statement) {
            $selectKey = $statement->getSelectKey();
            if ($selectKey === null) {
                continue;
            }
            if ($statement->getKind() !== StatementIr::KIND_INSERT) {
                throw new MapperParseException('<selectKey> is only allowed inside <insert>');
            }
            if ($selectKey->getKeyProperty() !== null && $mapper->getInterface() === null) {
                throw new MapperParseException('<selectKey keyProperty> requires mapper interface');
            }
            if ($selectKey->getKeyFromParam() !== null && $mapper->getInterface() === null) {
                throw new MapperParseException('<selectKey keyFromParam> requires mapper interface');
            }

            $type = $statement->getReturnType() ?? 'mixed';
            if ($type === 'mixed') {
                continue;
            }
            if (in_array($type, ['void', 'bool', 'array', 'iterable', 'null'], true)) {
                throw new MapperParseException("Unsupported return type with selectKey: {$type}");
            }
            if ($this->isBuiltinType($type) && !in_array($type, ['int', 'string'], true)) {
                throw new MapperParseException("Unsupported return type with selectKey: {$type}");
            }

            $resultType = $selectKey->getResultType();
            if ($resultType !== null && $resultType !== $type) {
                throw new MapperParseException(
                    "selectKey resultType '{$resultType}' does not match method return type '{$type}'"
                );
            }
            if ($selectKey->getKeyProperty() !== null && $selectKey->getKeyParam() === null) {
                throw new MapperParseException('selectKey keyProperty could not be resolved');
            }
        }
    }

    private function validateInsertReturningScalar(StatementIr $statement): void
    {
        $returning = $statement->getReturning();
        if ($returning === null || $returning === '*') {
            return;
        }
        if ($statement->getKind() !== StatementIr::KIND_INSERT) {
            throw new MapperParseException('returning is only allowed inside <insert>');
        }
        if ($statement->getResultMapId() !== null) {
            throw new MapperParseException('returning scalar cannot be combined with resultMap');
        }

        $type = $statement->getReturnType() ?? 'mixed';
        if ($type === 'mixed') {
            return;
        }
        if (in_array($type, ['void', 'bool', 'array', 'iterable', 'null'], true)) {
            throw new MapperParseException("Unsupported return type with returning: {$type}");
        }
        if ($this->isBuiltinType($type) && !in_array($type, ['int', 'string'], true)) {
            throw new MapperParseException("Unsupported return type with returning: {$type}");
        }
    }

    private function validateInsertReturningObjectType(MapperIr $mapper, StatementIr $statement): void
    {
        if ($statement->getReturning() !== '*') {
            return;
        }
        if ($statement->getKind() !== StatementIr::KIND_INSERT) {
            throw new MapperParseException('returning is only allowed inside <insert>');
        }

        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            throw new MapperParseException('insert returning="*" requires resultMap');
        }
        $resultMap = $mapper->getResultMap($resultMapId);
        if ($resultMap === null) {
            throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
        }

        $type = $statement->getReturnType() ?? 'mixed';
        $assignToParam = $statement->getAssignToParam();
        if ($assignToParam !== null && $mapper->getInterface() === null) {
            throw new MapperParseException('assignToParam requires a mapper interface');
        }
        if (in_array($type, ['self', 'static', 'parent'], true)) {
            throw new MapperParseException("Unsupported return type '{$type}' for insert returning");
        }

        if ($type === 'mixed') {
            trigger_error(
                "Return type 'mixed' for insert returning is allowed but not recommended: {$statement->getId()}",
                E_USER_WARNING
            );
            return;
        }

        if ($assignToParam !== null && $type === 'void') {
            return;
        }

        if ($type === 'array' || $type === 'iterable') {
            if ($assignToParam !== null) {
                throw new MapperParseException("Unsupported return type '{$type}' with assignToParam");
            }
            return;
        }

        $expected = $this->normalizeClassName($resultMap->getType());
        $actual = $this->normalizeClassName($type);
        if ($expected !== $actual) {
            throw new MapperParseException(
                "Insert returning type '{$type}' does not match resultMap type '{$resultMap->getType()}'"
            );
        }
    }

    private function validateInsertReturningRawType(StatementIr $statement): void
    {
        if ($statement->getReturning() !== '*' || $statement->getResultMapId() !== null) {
            return;
        }
        if ($statement->getKind() !== StatementIr::KIND_INSERT) {
            throw new MapperParseException('returning is only allowed inside <insert>');
        }

        $type = $statement->getReturnType() ?? 'mixed';
        if (in_array($type, ['self', 'static', 'parent'], true)) {
            throw new MapperParseException("Unsupported return type '{$type}' for insert returning");
        }

        if ($type === 'mixed') {
            trigger_error(
                "Return type 'mixed' for insert returning is allowed but not recommended: {$statement->getId()}",
                E_USER_WARNING
            );
            return;
        }

        if ($type === 'array' || $type === 'iterable') {
            return;
        }

        throw new MapperParseException("Unsupported return type with returning: {$type}");
    }
}
