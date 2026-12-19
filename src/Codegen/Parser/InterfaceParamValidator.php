<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\SignatureTypeIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Policy\PolicyScopeProvider;

final class InterfaceParamValidator
{
    use MapperParserHelpers;

    /** @var array<string, SignatureTypeIr> */
    private array $unused;

    private function __construct(
        private readonly string $interface,
        private readonly StatementIr $statement,
        private readonly MethodSignatureIr $signature,
    ) {
        $this->unused = $signature->parameters;
    }

    /** Only bind available methods here. Report missing methods in normal validation order. */
    public static function bindSignatures(MapperIr $mapper): void
    {
        $interface = $mapper->getInterface();
        if ($interface === null) {
            return;
        }
        foreach ($mapper->getStatements() as $statement) {
            $signature = $interface->methods[$statement->getId()] ?? null;
            if ($signature !== null) {
                $statement->setMethodSignature($signature);
            }
        }
    }

    public static function validate(MapperIr $mapper): void
    {
        $interface = $mapper->getInterface();
        if ($interface === null) {
            return;
        }
        foreach ($mapper->getStatements() as $statement) {
            $method = $statement->getId();
            $signature = $interface->methods[$method]
                ?? throw new MapperParseException("Method not found in interface {$interface->name}: {$method}");

            (new self($interface->name, $statement, $signature))->validateStatement($mapper);
        }
    }

    private function validateStatement(MapperIr $mapper): void
    {
        // Run in diagnostic order. A key target is resolved before checking the key source.
        $bulk = $this->statement->getBulkParam();
        if ($bulk !== null) {
            $this->validateBulkParameter($bulk);
        }
        $placeholders = $this->validateSql($bulk);
        $this->validateQueryModifiers($mapper);
        $this->validatePolicies();
        $this->validateBindings();
        $key = $this->statement->getSelectKey();
        if ($key !== null) {
            $this->validateSelectKey($key, $placeholders);
        }
        $this->validateDynamicSql();
        $keySource = $key?->getKeyFromParam();
        if ($keySource !== null) {
            $this->validateKeySource($keySource);
        }
        $writeMap = $this->statement->getWriteMapId();
        if ($writeMap !== null) {
            $this->validateWriteMap($mapper, $writeMap);
        }
        $assignment = $this->statement->getAssignToParam();
        if ($assignment !== null) {
            $this->validateAssignment($mapper, $assignment);
        }

        if ($this->unused !== []) {
            throw new MapperParseException(
                'Interface parameters not used in SQL for ' . $this->statement->getId() . ': ' . implode(', ', array_keys($this->unused))
            );
        }
    }

    private function useParameter(string $name, string $context): SignatureTypeIr
    {
        $type = $this->signature->parameters[$name]
            ?? throw new MapperParseException("Unknown parameter '{$name}' for {$context} in {$this->interface}");
        unset($this->unused[$name]);
        return $type;
    }

    private function validateBulkParameter(string $name): void
    {
        $method = $this->statement->getId();
        $type = $this->signature->parameters[$name]
            ?? throw new MapperParseException("Unknown bulkParam '{$name}' for method {$method} in {$this->interface}");
        if (!$type->acceptsCollection()) {
            throw new MapperParseException("bulkParam '{$name}' must be array/iterable in {$this->interface}");
        }
        unset($this->unused[$name]);
    }

    /** @return list<string> */
    private function validateSql(?string $bulk): array
    {
        $method = $this->statement->getId();
        $bindings = $this->statement->getBindNames();
        if ($bindings !== []) {
            $collisions = array_intersect($bindings, array_keys($this->signature->parameters));
            if ($collisions !== []) {
                throw new MapperParseException(
                    'Bind name collides with method parameter for ' . $method . ': ' . implode(', ', $collisions)
                );
            }
        }

        $bound = $this->statement->getParamNames();
        $text = $this->statement->getTextParams();
        $params = $text === [] ? $bound : array_values(array_unique([...$bound, ...$text]));
        $objects = null;
        foreach ($params as $param) {
            [$root, $property] = SqlTextProcessor::validatePropertyPath($param, 'SQL placeholder');
            if ($root === $bulk) {
                continue;
            }
            $type = $this->signature->parameters[$root] ?? null;
            if ($type === null) {
                if ($bulk !== null) {
                    throw new MapperParseException(
                        "Bulk placeholder '{$param}' must reference method parameter or bulk item field in {$this->interface}"
                    );
                }
                $objects ??= $this->signature->objectParameters();
                if ($property !== null || $objects === []) {
                    throw new MapperParseException("Unknown parameter '{$root}' for method {$method} in {$this->interface}");
                }
                if (count($objects) > 1) {
                    throw new MapperParseException(
                        "Ambiguous property '{$param}' for SQL placeholder in {$this->interface}; use param.property"
                    );
                }
                unset($this->unused[array_key_first($objects)]);
                continue;
            }
            unset($this->unused[$root]);
            $this->validateValue($type, $property, $param, 'SQL placeholder', $text !== [] && !in_array($param, $bound, true));
        }
        return $params;
    }

    private function validateValue(
        SignatureTypeIr $type,
        ?string $property,
        string $param,
        string $context,
        bool $textOnly = false,
    ): void {
        $valid = $property !== null
            ? $type->isObject()
            : $type->acceptsScalarBinding() || ($textOnly && $this->isTextParamType($type));
        if (!$valid) {
            throw new MapperParseException(
                "Unsupported parameter type for {$context} '{$param}' in {$this->interface}::{$this->statement->getId()}()"
            );
        }
    }

    private function isTextParamType(SignatureTypeIr $type): bool
    {
        $class = $type->className();
        return $type->name === 'array' || ($class !== null && is_a($class, \Stringable::class, true));
    }

    private function validateQueryModifiers(MapperIr $mapper): void
    {
        foreach ([
            'criteria' => $this->statement->getCriteriaId(),
            'projection' => $this->statement->getProjectionId(),
            'pagination' => $this->statement->getPaginationId(),
        ] as $kind => $id) {
            if ($id === null) {
                continue;
            }
            $class = $mapper->getNamespace() . '\\' . $id;
            $name = $this->signature->firstParameterOfClass($class)
                ?? throw new MapperParseException("{$kind} '{$id}' requires parameter of type '{$class}'");
            unset($this->unused[$name]);
        }
    }

    private function validatePolicies(): void
    {
        $deleted = $this->statement->getWithDeletedParam();
        if ($deleted !== null) {
            $type = $this->useParameter($deleted, 'withDeletedParam');
            if (!in_array(strtolower((string)$type->name), ['bool', 'boolean'], true)) {
                throw new MapperParseException("withDeletedParam '{$deleted}' must be bool in {$this->interface}");
            }
        }
        $scope = $this->statement->getPolicyScopeParam();
        if ($scope !== null) {
            $class = $this->useParameter($scope, 'policyScopeParam')->className();
            if ($class === null || !is_a($class, PolicyScopeProvider::class, true)) {
                throw new MapperParseException(
                    "policyScopeParam '{$scope}' must implement \\Archetype\\Policy\\PolicyScopeProvider in {$this->interface}"
                );
            }
        }
        $tenant = $this->statement->getTenantParam();
        if ($tenant !== null) {
            $this->validatePolicyScalar($tenant, 'tenantParam');
        }
        foreach ($this->statement->getAuditBindParams() as $actor) {
            $this->validatePolicyScalar($actor, 'auditActorParam');
        }
    }

    private function validatePolicyScalar(string $name, string $context): void
    {
        if (!$this->useParameter($name, $context)->acceptsScalarBinding()) {
            throw new MapperParseException("{$context} '{$name}' must be scalar in {$this->interface}");
        }
    }

    private function validateBindings(): void
    {
        foreach ($this->statement->getBindParams() as $param) {
            [$root, $property] = SqlTextProcessor::validatePropertyPath($param, 'bind');
            $this->validateValue($this->useParameter($root, 'bind'), $property, $param, 'bind');
        }
    }

    /** @param list<string> $sqlParameters */
    private function validateSelectKey(SelectKeyIr $key, array $sqlParameters): void
    {
        $bound = $key->getParams();
        $params = [...$bound, ...$key->getTextParams()];
        if ($key->getKeyProperty() !== null) {
            [$name, $property] = $this->resolveKeyPropertyTarget($key->getKeyProperty(), [...$sqlParameters, ...$params]);
            $this->statement->setSelectKey(new SelectKeyIr(
                $key->getSql(),
                $key->getOrder(),
                $key->getResultType(),
                $bound,
                $key->getTextParams(),
                $property,
                $name,
                $key->getKeyFromParam(),
                $this->signature->parameterClass($name),
            ));
            // Object arguments can receive a generated key without appearing in SQL.
            $this->unused = array_diff_key($this->unused, $this->signature->objectParameters());
        }
        foreach ($params as $param) {
            [$root, $property] = SqlTextProcessor::validatePropertyPath($param, 'selectKey placeholder');
            $type = $this->useParameter($root, 'selectKey');
            $this->validateValue($type, $property, $param, 'selectKey placeholder', !in_array($param, $bound, true));
        }
    }

    /**
     * @param string[] $placeholderParams
     * @return array{string, string}
     */
    private function resolveKeyPropertyTarget(string $raw, array $placeholderParams): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            throw new MapperParseException('selectKey keyProperty is empty');
        }
        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MapperParseException("Unsupported keyProperty path: {$raw}");
        }
        foreach ($parts as $part) {
            if (!$this->isValidIdentifier($part)) {
                throw new MapperParseException("Invalid keyProperty: {$raw}");
            }
        }

        if (count($parts) === 2) {
            [$name, $property] = $parts;
        } else {
            $property = $parts[0];
            $objects = $this->signature->objectParameters();
            $name = match (count($objects)) {
                0 => throw new MapperParseException("keyProperty '{$raw}' requires an object parameter"),
                1 => array_key_first($objects),
                default => throw new MapperParseException("Ambiguous keyProperty '{$raw}'; use param.property"),
            };
        }

        $type = $this->signature->parameters[$name] ?? null;
        if ($type === null || !$type->isObject()) {
            throw new MapperParseException("keyProperty '{$raw}' must reference an object parameter");
        }
        if ($type->builtin || $type->allowsNull) {
            throw new MapperParseException("keyProperty '{$raw}' requires a non-null class parameter");
        }
        if (in_array($name, $placeholderParams, true)) {
            throw new MapperParseException("Object parameter '{$name}' cannot be used in SQL placeholders");
        }
        return [$name, $property];
    }

    private function validateDynamicSql(): void
    {
        foreach ($this->statement->getTestParams() as $param) {
            [$root, $property] = SqlTextProcessor::validatePropertyPath($param, 'test expression');
            $type = $this->useParameter($root, 'test expression');
            if ($property !== null && !$type->isObject() && !($type->builtin && $type->acceptsCollection())) {
                throw new MapperParseException("Unsupported parameter type for test expression '{$param}' in {$this->interface}");
            }
        }
        foreach ($this->statement->getForeachCollections() as $name) {
            if (!$this->useParameter($name, 'foreach collection')->acceptsCollection()) {
                throw new MapperParseException("Unsupported parameter type for foreach collection '{$name}' in {$this->interface}");
            }
        }
    }

    private function validateKeySource(string $name): void
    {
        if (!$this->useParameter($name, 'selectKey keyFromParam')->acceptsScalarBinding()) {
            throw new MapperParseException(
                "Unsupported parameter type for selectKey keyFromParam '{$name}' in {$this->interface}"
            );
        }
    }

    private function validateWriteMap(MapperIr $mapper, string $id): void
    {
        $map = $mapper->getWriteMap($id) ?? throw new MapperParseException("Unknown writeMap id: {$id}");
        $target = $this->normalizeClassName($map->getType());
        $name = $this->statement->getWriteParam();
        if ($name !== null) {
            if ($this->useParameter($name, 'writeMap')->className() !== $target) {
                throw new MapperParseException("writeParam '{$name}' does not match writeMap type '{$map->getType()}'");
            }
            return;
        }

        foreach ($this->signature->parameters as $candidate => $type) {
            if ($type->className() !== $target) {
                continue;
            }
            if ($name !== null) {
                throw new MapperParseException("writeMap '{$id}' is ambiguous; use writeParam");
            }
            $name = $candidate;
        }
        if ($name === null) {
            throw new MapperParseException("writeMap '{$id}' requires parameter of type '{$map->getType()}'");
        }
        $this->statement->setWriteParam($name);
        unset($this->unused[$name]);
    }

    private function validateAssignment(MapperIr $mapper, string $name): void
    {
        $type = $this->useParameter($name, 'assignToParam');
        if ($type->className() === null || $type->allowsNull) {
            throw new MapperParseException("assignToParam '{$name}' requires a non-null class parameter in {$this->interface}");
        }
        $map = $mapper->getResultMap($this->statement->getResultMapId() ?? '');
        if ($map !== null && $type->className() !== $this->normalizeClassName($map->getType())) {
            throw new MapperParseException(
                "assignToParam '{$name}' must match resultMap type '{$map->getType()}' in {$this->interface}"
            );
        }
    }
}
