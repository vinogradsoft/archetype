<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\PhpNames;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\ScalarType;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDialect;

final class ReturnTypeValidator
{
    use PhpNames;

    public function __construct(private readonly ?SqlDialect $dialect = null) {}

    public function validate(LinkedMapping $linked): void
    {
        $mapper = $linked->mapper;
        foreach ($linked->statements as $entry) {
            $statement = $entry->statement;
            try {
                if ($statement->select !== null) {
                    $this->validateSelectReturnType($statement, $entry->resultMap);
                    continue;
                }
                if ($statement->insert?->returning === '*') {
                    if ($entry->resultMap !== null) {
                        $this->validateInsertReturningObjectType($statement, $entry->resultMap);
                    } else {
                        $this->validateInsertReturningRawType($statement);
                    }
                    continue;
                }
                $this->validateDmlReturnType($statement);
                if ($statement->insert?->returning !== null) {
                    $this->validateScalarKey($statement, 'returning');
                }
                if ($statement->insert?->selectKey !== null) {
                    $this->validateSelectKey($statement, $statement->insert->selectKey);
                }
            } catch (MappingException $error) {
                throw $error->inStatement($statement);
            }
        }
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
            if ($insert === null || $insert->requiresLastInsertId() || $insert->insert?->selectKey !== null) {
                continue;
            }
            if ($insert->insert?->returning !== null && $insert->insert->returning !== '*') {
                continue;
            }
            if ($insert->insert?->assignToParam !== null && $insert->resultMapId === $map->getId()) {
                continue;
            }
            throw new MappingException(
                "Insert '{$id}' must provide the generated id for resultMap '{$map->getId()}' through a scalar key or assignToParam"
            );
        }
    }

    private function validateSelectReturnType(StatementIr $statement, ?ResultMapIr $resultMap): void
    {
        $type = $statement->getReturnType() ?? 'mixed';
        $selectResultType = $statement->select->resultType;

        if ($statement->select->stream && $type !== 'iterable' && $type !== 'mixed') {
            throw new MappingException(
                "stream select requires return type 'iterable' (or 'mixed'): {$statement->id}"
            );
        }

        if ($selectResultType !== null) {
            if ($selectResultType !== 'array' && ScalarType::tryFrom($selectResultType) === null) {
                throw new MappingException(
                    "Unsupported select resultType: {$selectResultType} in '{$statement->id}'. "
                    . 'Use int, float, string, bool or array. Map objects with a resultMap.'
                );
            }

            if ($selectResultType === 'array') {
                if ($type === 'mixed') {
                    trigger_error(
                        "Return type 'mixed' for select is allowed but not recommended: {$statement->id}",
                        E_USER_WARNING
                    );
                    return;
                }
                if ($type === 'array' || $type === 'iterable') {
                    return;
                }
                throw new MappingException("Unsupported return type for select resultType: {$type}");
            }

            if ($type === 'mixed') {
                trigger_error(
                    "Return type 'mixed' for select is allowed but not recommended: {$statement->id}",
                    E_USER_WARNING
                );
                return;
            }

            if ($type === 'array' || $type === 'iterable') {
                return;
            }

            if (!$this->isBuiltinType($type) || $type === 'null' || $type === 'void') {
                throw new MappingException("Unsupported return type for select resultType: {$type}");
            }

            if ($type !== $selectResultType) {
                throw new MappingException(
                    "Select resultType '{$selectResultType}' does not match return type '{$type}'"
                );
            }
            return;
        }

        if ($type === 'mixed') {
            trigger_error(
                "Return type 'mixed' for select is allowed but not recommended: {$statement->id}",
                E_USER_WARNING
            );
            return;
        }

        if ($type === 'array' || $type === 'iterable') {
            return;
        }

        if ($this->isBuiltinType($type)) {
            throw new MappingException("Unsupported return type for select: {$type}");
        }

        if ($resultMap === null) {
            throw new MappingException('Select without resultMap is not allowed');
        }

        $expected = $this->normalizeClassName($resultMap->getType());
        $actual = $this->normalizeClassName($type);
        if ($expected !== $actual) {
            throw new MappingException(
                "Select return type '{$type}' does not match resultMap type '{$resultMap->getType()}'"
            );
        }
    }

    private function validateDmlReturnType(StatementIr $statement): void
    {
        $type = $statement->getReturnType() ?? 'mixed';
        $kind = $statement->kind;
        if ($statement->requiresLastInsertId()) {
            $this->validateImplicitKey($statement);
        }

        if (in_array($type, ['mixed', 'void', 'bool', 'int'], true)
            || ($kind === StatementIr::KIND_INSERT && $type === 'string')) {
            return;
        }
        throw new MappingException("Unsupported return type for {$kind}: {$type}");
    }

    private function validateImplicitKey(StatementIr $statement): void
    {
        $upsert = $statement->insert?->upsert;
        if ($upsert !== null && !$upsert->explicitTarget) {
            throw new MappingException(
                "Insert '{$statement->id}' uses ON DUPLICATE KEY UPDATE. lastInsertId cannot identify the affected row reliably. "
                . 'Declare a bool or void result.'
            );
        }
        $updates = $upsert->writesOnConflict
            ?? SqlClauses::hasConflictUpdate($statement->sql, $this->dialect?->lexerMode() ?? 'standard');
        if ($updates) {
            throw new MappingException(
                "Insert '{$statement->id}' uses ON CONFLICT DO UPDATE. Specify returning to retrieve the affected key."
            );
        }
    }

    private function validateSelectKey(StatementIr $statement, SelectKeyIr $key): void
    {
        if ($key->keyProperty !== null && $statement->signature === null) {
            throw new MappingException('<selectKey keyProperty> requires mapper interface');
        }
        if ($key->keyFromParam !== null && $statement->signature === null) {
            throw new MappingException('<selectKey keyFromParam> requires mapper interface');
        }
        $this->validateScalarKey($statement, 'selectKey');
        $type = $statement->getReturnType() ?? 'mixed';
        if ($type !== 'mixed' && $key->resultType !== null && $key->resultType !== $type) {
            throw new MappingException(
                "selectKey resultType '{$key->resultType}' does not match method return type '{$type}'"
            );
        }
    }

    private function validateScalarKey(StatementIr $statement, string $source): void
    {
        $type = $statement->getReturnType() ?? 'mixed';
        if (!in_array($type, ['mixed', 'int', 'string'], true)) {
            throw new MappingException("Unsupported return type with {$source}: {$type}");
        }
    }

    private function validateInsertReturningObjectType(StatementIr $statement, ResultMapIr $resultMap): void
    {
        $type = $statement->getReturnType() ?? 'mixed';
        $assignToParam = $statement->insert->assignToParam;
        if ($assignToParam !== null && $statement->signature === null) {
            throw new MappingException('assignToParam requires a mapper interface');
        }

        if ($type === 'mixed') {
            trigger_error(
                "Return type 'mixed' for insert returning is allowed but not recommended: {$statement->id}",
                E_USER_WARNING
            );
            return;
        }

        if ($assignToParam !== null && $type === 'void') {
            return;
        }

        if ($type === 'array' || $type === 'iterable') {
            if ($assignToParam !== null) {
                throw new MappingException("Unsupported return type '{$type}' with assignToParam");
            }
            return;
        }

        $expected = $this->normalizeClassName($resultMap->getType());
        $actual = $this->normalizeClassName($type);
        if ($expected !== $actual) {
            throw new MappingException(
                "Insert returning type '{$type}' does not match resultMap type '{$resultMap->getType()}'"
            );
        }
    }

    private function validateInsertReturningRawType(StatementIr $statement): void
    {
        $type = $statement->getReturnType() ?? 'mixed';

        if ($type === 'mixed') {
            trigger_error(
                "Return type 'mixed' for insert returning is allowed but not recommended: {$statement->id}",
                E_USER_WARNING
            );
            return;
        }

        if ($type === 'array' || $type === 'iterable') {
            return;
        }

        throw new MappingException("Unsupported return type with returning: {$type}");
    }
}
