<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Dialect\SelectKeySource;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlDialect;
use Archetype\Util\Identifier;

/** @internal Resolve the active methods before any consumer inspects parameter order or cache eligibility. */
final class StatementLinker
{
    /**
     * @param array<string, MapColumns<ResultMapIr>> $results
     * @param array<string, MapColumns<WriteMapIr>> $writes
     */
    public function __construct(
        private readonly array $results,
        private readonly array $writes,
        private readonly ?SqlDialect $dialect,
    ) {}

    /** @return array<string, LinkedStatement> */
    public function link(MapperIr $mapper): array
    {
        $statements = [];
        foreach ($mapper->getStatements() as $id => $statement) {
            try {
                $statements[$id] = $this->resolve($mapper, $statement);
            } catch (MappingException $error) {
                throw $error->inStatement($statement);
            }
        }
        return $statements;
    }

    private function resolve(MapperIr $mapper, StatementIr $statement): LinkedStatement
    {
        $resultId = $statement->resultMapId;
        $resultMap = $resultId === null ? null : $this->results[$resultId]->map
            ?? throw MappingException::unknownReference($statement, 'resultMap', $resultId);
        $writeId = $statement->write?->writeMapId;
        $writeMap = $writeId === null ? null : $this->writes[$writeId]
            ?? throw MappingException::unknownReference($statement, 'writeMap', $writeId);
        $criteriaId = $statement->select?->criteriaId;
        $criteria = $criteriaId === null ? null : $mapper->getCriteria($criteriaId)
            ?? throw MappingException::unknownReference($statement, 'criteria', $criteriaId);
        $projectionId = $statement->select?->projectionId;
        $projection = $projectionId === null ? null : $mapper->getProjection($projectionId)
            ?? throw MappingException::unknownReference($statement, 'projection', $projectionId);
        $paginationId = $statement->select?->paginationId;
        $pagination = $paginationId === null ? null : $mapper->getPagination($paginationId)
            ?? throw MappingException::unknownReference($statement, 'pagination', $paginationId);

        if ($statement->insert?->selectKey !== null) {
            $this->linkKeyRead($mapper, $statement);
        }
        // A missing method is a contract error. Check it in declaration order after name collisions.
        $signature = $mapper->getInterface()->methods[$statement->id] ?? null;
        if ($signature !== null) {
            $statement->bindSignature($signature);
            if ($statement->insert?->selectKey?->keyProperty !== null) {
                $this->linkKey($statement, $signature);
            }
            if ($writeMap !== null && $statement->write->writeParam === null) {
                $this->linkWrite($writeMap, $statement, $signature);
            }
        }

        $params = new ParameterLinker($mapper, $statement);
        return new LinkedStatement(
            $statement, $params->paths(), $params->modifiers(), $resultMap, $writeMap, $criteria, $projection, $pagination,
        );
    }

    /** Resolve the key's own inputs before inferring or verifying the method signature. */
    private function linkKeyRead(MapperIr $mapper, StatementIr $statement): void
    {
        $key = $statement->insert->selectKey;
        $filter = $mapper->getGlobalFilter();
        $deleted = $mapper->getSoftDeleteColumn();
        if ($key->sql === '' || ($statement->tenantParam === null && $filter === null && $deleted === null)) {
            return;
        }
        try {
            if ($key->inputs->hasText || $key->inputs->textParams !== []) {
                throw new \RuntimeException('Text substitution makes the row source variable');
            }
            $dialects = SelectKeySource::resolve($key->sql, $this->dialect, $statement->tenantColumn, $deleted, $filter?->getSql());
        } catch (\RuntimeException|\InvalidArgumentException $error) {
            throw new MappingException(
                "Invalid selectKey for insert '{$statement->id}': " . $error->getMessage()
                . '. Use a single-table SELECT, keyFromParam, returning or the driver key.', previous: $error,
            );
        }
        $scope = $dialects === null ? new SelectOptionsIr(
            softDeleteColumn: $deleted,
            globalFilters: $filter === null ? [] : [$filter->getSql()],
            globalFilterParams: array_values($filter?->getParams() ?? []),
        ) : null;
        $statement->bindSelectKey($key->withRead($scope, $dialects ?? []));
    }

    private function linkKey(StatementIr $statement, MethodSignatureIr $signature): void
    {
        $key = $statement->insert->selectKey;
        $target = $key->keyProperty;
        [$name, $property] = $this->resolveKeyPropertyTarget($signature, $target, [
            ...$statement->inputs->params, ...$statement->inputs->textParams, ...$key->inputs->params, ...$key->inputs->textParams,
        ]);
        $statement->bindSelectKey($key->withRecipient($name, $property, $signature->parameterClass($name)));
    }

    /**
     * @param string[] $placeholderParams
     * @return array{string, string}
     */
    private function resolveKeyPropertyTarget(MethodSignatureIr $signature, string $raw, array $placeholderParams): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            throw new MappingException('selectKey keyProperty is empty');
        }
        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MappingException("Unsupported keyProperty path: {$raw}");
        }
        foreach ($parts as $part) {
            if (!Identifier::isValid($part)) {
                throw new MappingException("Invalid keyProperty: {$raw}");
            }
        }

        if (count($parts) === 2) {
            [$name, $property] = $parts;
        } else {
            $property = $parts[0];
            $objects = $signature->objectParameters();
            $name = match (count($objects)) {
                0 => throw new MappingException("keyProperty '{$raw}' requires an object parameter"),
                1 => array_key_first($objects),
                default => throw new MappingException("Ambiguous keyProperty '{$raw}'; use param.property"),
            };
        }

        $type = $signature->parameters[$name] ?? null;
        if ($type === null || !$type->isObject()) {
            throw new MappingException("keyProperty '{$raw}' must reference an object parameter");
        }
        if ($type->builtin || $type->allowsNull) {
            throw new MappingException("keyProperty '{$raw}' requires a non-null class parameter");
        }
        if (in_array($name, $placeholderParams, true)) {
            throw new MappingException("Object parameter '{$name}' cannot be used in SQL placeholders");
        }
        return [$name, $property];
    }

    /** @param MapColumns<WriteMapIr> $columns */
    private function linkWrite(MapColumns $columns, StatementIr $statement, MethodSignatureIr $signature): void
    {
        $map = $columns->map;
        $id = $map->getId();
        $name = null;
        foreach ($signature->parameters as $candidate => $type) {
            if ($type->className() !== $columns->type) {
                continue;
            }
            if ($name !== null) {
                throw new MappingException("writeMap '{$id}' is ambiguous; use writeParam");
            }
            $name = $candidate;
        }
        if ($name === null) {
            throw new MappingException("writeMap '{$id}' requires parameter of type '{$map->getType()}'");
        }
        $statement->bindWriteParam($name);
    }
}
