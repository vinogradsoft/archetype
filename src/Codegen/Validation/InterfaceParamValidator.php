<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\PhpNames;
use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\SignatureTypeIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\Linking\LinkedStatement;
use Archetype\Codegen\MappingException;
use Archetype\Policy\PolicyScopeProvider;

final class InterfaceParamValidator
{
    use PhpNames;

    /** @var array<string, SignatureTypeIr> */
    private array $unused;
    private readonly StatementIr $statement;
    private readonly MethodSignatureIr $signature;

    private function __construct(
        private readonly string $interface,
        private readonly LinkedStatement $linked,
    ) {
        $this->statement = $linked->statement;
        $this->signature = $this->statement->signature
            ?? throw new MappingException("Method not found in interface {$interface}: {$this->statement->id}");
        $this->unused = $this->signature->parameters;
    }

    public static function validate(LinkedMapping $linked): void
    {
        $interface = $linked->mapper->getInterface();
        if ($interface === null) {
            return;
        }
        foreach ($linked->statements as $entry) {
            try {
                (new self($interface->name, $entry))->validateStatement();
            } catch (MappingException $error) {
                throw $error->inStatement($entry->statement);
            }
        }
    }

    private function validateStatement(): void
    {
        $bulk = $this->statement->write?->bulkParam;
        if ($bulk !== null) {
            $this->validateBulkParameter($bulk);
        }
        $this->validateSql($bulk);
        foreach ($this->linked->modifiers as $name) {
            unset($this->unused[$name]);
        }
        $this->validatePolicies();
        $this->validateBindings();
        $key = $this->statement->insert?->selectKey;
        if ($key !== null) {
            $this->validateSelectKey($key);
        }
        $this->validateDynamicSql();
        $keySource = $key?->keyFromParam;
        if ($keySource !== null) {
            $this->validateKeySource($keySource);
        }
        if ($this->linked->writeMap !== null) {
            $this->validateWriteMap();
        }
        $assignment = $this->statement->insert?->assignToParam;
        if ($assignment !== null) {
            $this->validateAssignment($assignment);
        }

        if ($this->unused !== []) {
            throw new MappingException(
                'Interface parameters not used in SQL for ' . $this->statement->id . ': ' . implode(', ', array_keys($this->unused))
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
        $method = $this->statement->id;
        $type = $this->signature->parameters[$name]
            ?? throw new MappingException("Unknown bulkParam '{$name}' for method {$method} in {$this->interface}");
        if (!$type->acceptsCollection()) {
            throw new MappingException("bulkParam '{$name}' must be array/iterable in {$this->interface}");
        }
        unset($this->unused[$name]);
    }

    private function validateSql(?string $bulk): void
    {
        $method = $this->statement->id;
        $bindings = $this->statement->inputs->bindNames;
        if ($bindings !== []) {
            $collisions = array_intersect($bindings, array_keys($this->signature->parameters));
            if ($collisions !== []) {
                throw new MappingException(
                    'Bind name collides with method parameter for ' . $method . ': ' . implode(', ', $collisions)
                );
            }
        }

        $bound = $this->statement->inputs->params;
        $text = $this->statement->inputs->textParams;
        $params = $text === [] ? $bound : array_values(array_unique([...$bound, ...$text]));
        foreach ($params as $param) {
            [$root, $property] = $this->linked->paths[$param];
            if ($root === $bulk) {
                continue;
            }
            $type = $this->useParameter($root, 'SQL placeholder');
            $this->validateValue($type, $property, $param, 'SQL placeholder', $text !== [] && !in_array($param, $bound, true));
        }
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
                "Unsupported parameter type for {$context} '{$param}' in {$this->interface}::{$this->statement->id}()"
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
        $deleted = $this->statement->select?->withDeletedParam;
        if ($deleted !== null) {
            $type = $this->useParameter($deleted, 'withDeletedParam');
            if (!in_array(strtolower((string)$type->name), ['bool', 'boolean'], true)) {
                throw new MappingException("withDeletedParam '{$deleted}' must be bool in {$this->interface}");
            }
        }
        $scope = $this->statement->select?->policyScopeParam;
        if ($scope !== null) {
            $class = $this->useParameter($scope, 'policyScopeParam')->className();
            if ($class === null || !is_a($class, PolicyScopeProvider::class, true)) {
                throw new MappingException(
                    "policyScopeParam '{$scope}' must implement \\Archetype\\Policy\\PolicyScopeProvider in {$this->interface}"
                );
            }
        }
        $tenant = $this->statement->tenantParam;
        if ($tenant !== null) {
            $this->validatePolicyScalar($tenant, 'tenantParam');
        }
        $actor = $this->statement->write?->auditActorParam;
        if ($actor !== null) {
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
        foreach ($this->statement->inputs->bindParams as $param) {
            [$root, $property] = $this->linked->paths[$param];
            $this->validateValue($this->useParameter($root, 'bind'), $property, $param, 'bind');
        }
    }

    private function validateSelectKey(SelectKeyIr $key): void
    {
        $bound = $key->inputs->params;
        $params = [...$bound, ...$key->inputs->textParams];
        // Only the linked recipient can be used exclusively as an output.
        if ($key->keyParam !== null) {
            unset($this->unused[$key->keyParam]);
        }
        foreach ($params as $param) {
            [$root, $property] = $this->linked->paths[$param];
            $type = $this->useParameter($root, 'selectKey');
            $this->validateValue($type, $property, $param, 'selectKey placeholder', !in_array($param, $bound, true));
        }
    }

    private function validateDynamicSql(): void
    {
        foreach ($this->statement->inputs->testParams as $param) {
            [$root, $property] = $this->linked->paths[$param];
            $type = $this->useParameter($root, 'test expression');
            if ($property !== null && !$type->isObject() && !($type->builtin && $type->acceptsCollection())) {
                throw new MappingException("Unsupported parameter type for test expression '{$param}' in {$this->interface}");
            }
        }
        foreach (array_keys($this->statement->inputs->foreachCollections) as $name) {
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

    private function validateWriteMap(): void
    {
        $map = $this->linked->writeMap;
        $target = $this->normalizeClassName($map->getType());
        $name = $this->statement->write->writeParam ?? throw new \LogicException("Unlinked writeMap '{$map->getId()}'");
        if ($this->useParameter($name, 'writeMap')->className() !== $target) {
            throw new MappingException("writeParam '{$name}' does not match writeMap type '{$map->getType()}'");
        }
    }

    private function validateAssignment(string $name): void
    {
        $type = $this->useParameter($name, 'assignToParam');
        if ($type->className() === null || $type->allowsNull) {
            throw new MappingException("assignToParam '{$name}' requires a non-null class parameter in {$this->interface}");
        }
        $map = $this->linked->resultMap;
        if ($map !== null && $type->className() !== $this->normalizeClassName($map->getType())) {
            throw new MappingException(
                "assignToParam '{$name}' must match resultMap type '{$map->getType()}' in {$this->interface}"
            );
        }
    }
}
