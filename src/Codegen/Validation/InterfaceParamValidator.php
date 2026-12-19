<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\PhpNames;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\SignatureTypeIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Planning\ParameterBindingPlan;
use Archetype\Codegen\Planning\ParameterBindingPlanner;
use Archetype\Codegen\Planning\StatementPlanException;
use Archetype\Policy\PolicyScopeProvider;

final class InterfaceParamValidator
{
    use PhpNames;

    /** @var array<string, SignatureTypeIr> */
    private array $unused;

    private function __construct(
        private readonly string $interface,
        private readonly StatementIr $statement,
        private readonly MethodSignatureIr $signature,
        private readonly ParameterBindingPlanner $bindings,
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

    /** @return array<string, ParameterBindingPlan> */
    public static function validate(MapperIr $mapper, bool $complete): array
    {
        $interface = $mapper->getInterface();
        $plans = [];
        foreach ($mapper->getStatements() as $statement) {
            $method = $statement->getId();
            $bindings = new ParameterBindingPlanner($mapper, $statement);
            if ($interface !== null) {
                try {
                    $signature = $interface->methods[$method]
                        ?? throw new MappingException("Method not found in interface {$interface->name}: {$method}");
                    (new self($interface->name, $statement, $signature, $bindings))->validateStatement($mapper);
                } catch (MappingException $error) {
                    if (!$complete) {
                        throw $error;
                    }
                    throw new StatementPlanException($statement, $error->getMessage(), $error);
                }
            }
            if ($complete) {
                $plans[$method] = $bindings->plan();
            }
        }
        return $plans;
    }

    private function validateStatement(MapperIr $mapper): void
    {
        // Run in diagnostic order. A key target is resolved before checking the key source.
        $bulk = $this->statement->getBulkParam();
        if ($bulk !== null) {
            $this->validateBulkParameter($bulk);
        }
        $placeholders = $this->validateSql($bulk);
        foreach ($this->bindings->modifiers() as $name) {
            unset($this->unused[$name]);
        }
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
            throw new MappingException(
                'Interface parameters not used in SQL for ' . $this->statement->getId() . ': ' . implode(', ', array_keys($this->unused))
            );
        }
    }

    private function useParameter(string $name, string $context): SignatureTypeIr
    {
        $type = $this->signature->parameters[$name]
            ?? throw new MappingException("Unknown parameter '{$name}' for {$context} in {$this->interface}");
        unset($this->unused[$name]);
        return $type;
    }

    private function validateBulkParameter(string $name): void
    {
        $method = $this->statement->getId();
        $type = $this->signature->parameters[$name]
            ?? throw new MappingException("Unknown bulkParam '{$name}' for method {$method} in {$this->interface}");
        if (!$type->acceptsCollection()) {
            throw new MappingException("bulkParam '{$name}' must be array/iterable in {$this->interface}");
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
                throw new MappingException(
                    'Bind name collides with method parameter for ' . $method . ': ' . implode(', ', $collisions)
                );
            }
        }

        $bound = $this->statement->getParamNames();
        $text = $this->statement->getTextParams();
        $params = $text === [] ? $bound : array_values(array_unique([...$bound, ...$text]));
        foreach ($params as $param) {
            [$root, $property] = $this->bindings->reference($param, 'SQL placeholder');
            if ($root === $bulk) {
                continue;
            }
            $type = $this->useParameter($root, 'SQL placeholder');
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
            throw new MappingException(
                "Unsupported parameter type for {$context} '{$param}' in {$this->interface}::{$this->statement->getId()}()"
            );
        }
    }

    private function isTextParamType(SignatureTypeIr $type): bool
    {
        $class = $type->className();
        return $type->name === 'array' || ($class !== null && is_a($class, \Stringable::class, true));
    }

    private function validatePolicies(): void
    {
        $deleted = $this->statement->getWithDeletedParam();
        if ($deleted !== null) {
            $type = $this->useParameter($deleted, 'withDeletedParam');
            if (!in_array(strtolower((string)$type->name), ['bool', 'boolean'], true)) {
                throw new MappingException("withDeletedParam '{$deleted}' must be bool in {$this->interface}");
            }
        }
        $scope = $this->statement->getPolicyScopeParam();
        if ($scope !== null) {
            $class = $this->useParameter($scope, 'policyScopeParam')->className();
            if ($class === null || !is_a($class, PolicyScopeProvider::class, true)) {
                throw new MappingException(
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
            throw new MappingException("{$context} '{$name}' must be scalar in {$this->interface}");
        }
    }

    private function validateBindings(): void
    {
        foreach ($this->statement->getBindParams() as $param) {
            [$root, $property] = $this->bindings->reference($param, 'bind');
            $this->validateValue($this->useParameter($root, 'bind'), $property, $param, 'bind');
        }
    }

    /** @param list<string> $sqlParameters */
    private function validateSelectKey(SelectKeyIr $key, array $sqlParameters): void
    {
        $bound = $key->getParams();
        $params = [...$bound, ...$key->getTextParams()];
        $target = $key->getKeyProperty();
        if ($target !== null) {
            // A validated draft already stores the resolved recipient separately from the property.
            if ($key->getKeyParam() !== null) {
                $target = $key->getKeyParam() . '.' . $target;
            }
            [$name, $property] = $this->resolveKeyPropertyTarget($target, [...$sqlParameters, ...$params]);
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
            // Only the recipient can be used exclusively as an output.
            unset($this->unused[$name]);
        }
        foreach ($params as $param) {
            [$root, $property] = $this->bindings->reference($param, 'selectKey placeholder');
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
            throw new MappingException('selectKey keyProperty is empty');
        }
        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MappingException("Unsupported keyProperty path: {$raw}");
        }
        foreach ($parts as $part) {
            if (!$this->isValidIdentifier($part)) {
                throw new MappingException("Invalid keyProperty: {$raw}");
            }
        }

        if (count($parts) === 2) {
            [$name, $property] = $parts;
        } else {
            $property = $parts[0];
            $objects = $this->signature->objectParameters();
            $name = match (count($objects)) {
                0 => throw new MappingException("keyProperty '{$raw}' requires an object parameter"),
                1 => array_key_first($objects),
                default => throw new MappingException("Ambiguous keyProperty '{$raw}'; use param.property"),
            };
        }

        $type = $this->signature->parameters[$name] ?? null;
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

    private function validateDynamicSql(): void
    {
        foreach ($this->statement->getTestParams() as $param) {
            [$root, $property] = $this->bindings->reference($param, 'test expression');
            $type = $this->useParameter($root, 'test expression');
            if ($property !== null && !$type->isObject() && !($type->builtin && $type->acceptsCollection())) {
                throw new MappingException("Unsupported parameter type for test expression '{$param}' in {$this->interface}");
            }
        }
        foreach ($this->statement->getForeachCollections() as $name) {
            if (!$this->useParameter($name, 'foreach collection')->acceptsCollection()) {
                throw new MappingException("Unsupported parameter type for foreach collection '{$name}' in {$this->interface}");
            }
        }
    }

    private function validateKeySource(string $name): void
    {
        if (!$this->useParameter($name, 'selectKey keyFromParam')->acceptsScalarBinding()) {
            throw new MappingException(
                "Unsupported parameter type for selectKey keyFromParam '{$name}' in {$this->interface}"
            );
        }
    }

    private function validateWriteMap(MapperIr $mapper, string $id): void
    {
        $map = $mapper->getWriteMap($id) ?? throw new MappingException("Unknown writeMap id: {$id}");
        $target = $this->normalizeClassName($map->getType());
        $name = $this->statement->getWriteParam();
        if ($name !== null) {
            if ($this->useParameter($name, 'writeMap')->className() !== $target) {
                throw new MappingException("writeParam '{$name}' does not match writeMap type '{$map->getType()}'");
            }
            return;
        }

        foreach ($this->signature->parameters as $candidate => $type) {
            if ($type->className() !== $target) {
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
        $this->statement->setWriteParam($name);
        unset($this->unused[$name]);
    }

    private function validateAssignment(MapperIr $mapper, string $name): void
    {
        $type = $this->useParameter($name, 'assignToParam');
        if ($type->className() === null || $type->allowsNull) {
            throw new MappingException("assignToParam '{$name}' requires a non-null class parameter in {$this->interface}");
        }
        $map = $mapper->getResultMap($this->statement->getResultMapId() ?? '');
        if ($map !== null && $type->className() !== $this->normalizeClassName($map->getType())) {
            throw new MappingException(
                "assignToParam '{$name}' must match resultMap type '{$map->getType()}' in {$this->interface}"
            );
        }
    }
}
