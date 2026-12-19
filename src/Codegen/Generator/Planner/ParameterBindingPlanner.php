<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\Sql\InputSource;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\SqlTextProcessor;

/** @internal Resolve names while checking the signature, then plan reads after writeParam is known. */
final class ParameterBindingPlanner
{
    /** @var array<string, array{string, ?string}> Original path => argument and member. */
    private array $references = [];
    private readonly PropertyReadPlanner $reads;
    /** @var array{criteria?:string, projection?:string, pagination?:string}|null */
    private ?array $modifiers = null;

    public function __construct(private readonly MapperIr $mapper, private readonly StatementIr $statement)
    {
        $this->reads = new PropertyReadPlanner($mapper);
    }

    /** @return array{string, ?string} */
    public function reference(string $path, string $context): array
    {
        if (isset($this->references[$path])) {
            return $this->references[$path];
        }

        [$root, $property] = SqlTextProcessor::validatePropertyPath($path, $context);
        $signature = $this->statement->getMethodSignature();
        if ($signature !== null && !isset($signature->parameters[$root])) {
            $interface = $this->mapper->getInterface()?->name;
            if ($this->statement->getBulkParam() !== null) {
                throw new MapperParseException(
                    "Bulk placeholder '{$path}' must reference method parameter or bulk item field in {$interface}"
                );
            }
            $objects = $signature->objectParameters();
            if ($property !== null || $objects === []) {
                $where = match ($context) {
                    'SQL placeholder' => 'method ' . $this->statement->getId(),
                    'selectKey placeholder' => 'selectKey',
                    default => $context,
                };
                throw new MapperParseException("Unknown parameter '{$root}' for {$where} in {$interface}");
            }
            if (count($objects) > 1) {
                throw new MapperParseException("Ambiguous property '{$path}' for {$context} in {$interface}; use param.property");
            }
            $property = $root;
            $root = array_key_first($objects);
        }
        return $this->references[$path] = [$root, $property];
    }

    /** @return array{criteria?:string, projection?:string, pagination?:string} */
    public function modifiers(): array
    {
        if ($this->modifiers !== null) {
            return $this->modifiers;
        }
        $names = [];
        foreach ($this->statement->queryModifiers() as $kind => $id) {
            $signature = $this->statement->getMethodSignature();
            if ($signature === null) {
                throw new StatementPlanException(
                    $this->statement, ucfirst($kind) . " requires interface method for {$this->statement->getId()}",
                );
            }
            $class = $this->mapper->getNamespace() . '\\' . $id;
            $names[$kind] = $signature->firstParameterOfClass($class)
                ?? throw new MapperParseException("{$kind} '{$id}' requires parameter of type '{$class}'");
        }
        return $this->modifiers = $names;
    }

    public function plan(): ParameterBindingPlan
    {
        $statement = $this->statement;
        $signature = $statement->getMethodSignature();
        // With no interface these paths define the generated method signature.
        if ($signature === null) {
            $key = $statement->getSelectKey();
            foreach ([
                ...$statement->getParamNames(), ...$statement->getTextParams(), ...$statement->getTestParams(),
                ...$statement->getBindParams(), ...($key?->getParams() ?? []), ...($key?->getTextParams() ?? []),
            ] as $path) {
                $this->reference($path, 'SQL input');
            }
        }

        $write = $statement->getWriteMapId();
        $writeMap = $write !== null ? $this->mapper->getWriteMap($write) : null;
        $columns = WriteMapColumnPlanner::plan($this->mapper, $writeMap);
        $writeParam = $statement->getWriteParam();
        $inputs = [];
        foreach ($this->references as $path => [$root, $token]) {
            $type = $signature->parameters[$root] ?? null;
            if ($token === null) {
                $inputs[$path] = new ParameterBinding($path, InputSource::Argument, $root, $type);
                continue;
            }
            if ($root === $statement->getBulkParam()) {
                $inputs[$path] = self::local($path, InputSource::BulkItem);
                continue;
            }
            if ($type?->name === 'array') {
                $inputs[$path] = new ParameterBinding(
                    $path, InputSource::Argument, $root, $type, new PropertyRead($token, PropertyReadKind::ArrayKey),
                );
                continue;
            }

            $column = $root === $writeParam ? ($columns[$token] ?? null) : null;
            $property = $column['property'] ?? $token;
            $owner = $type?->className();
            $mapId = $root === $writeParam ? $writeMap?->getPropertyMapId() : null;
            $mapId ??= $owner !== null ? ($this->mapper->defaultPropertyMapIds()[$owner] ?? null) : null;
            $map = $mapId !== null ? $this->mapper->getPropertyMap($mapId) : null;
            $result = $map === null && $owner !== null ? $this->mapper->findResultMapByType($owner) : null;
            $embedded = null;
            try {
                if (isset($column['embeddable'])) {
                    [$property, $child] = explode('.', $property, 2);
                    $nested = $column['embeddable'];
                    $embedded = $this->reads->plan($child, $nested->getType(), null, $nested);
                }
                $read = $this->reads->plan($property, $owner, $map, $result);
            } catch (\RuntimeException $error) {
                throw new StatementPlanException(
                    $statement, "Invalid input '{$path}' for '{$statement->getId()}': " . $error->getMessage(), $error,
                );
            }
            $inputs[$path] = new ParameterBinding($path, InputSource::Argument, $root, $type, $read, $embedded);
        }
        foreach ($statement->getParamOrder() as $name) {
            $inputs[$name] ??= new ParameterBinding($name, InputSource::Argument, $name, $signature->parameters[$name] ?? null);
        }
        foreach ($statement->getBindNames() as $name) {
            $inputs[$name] = new ParameterBinding($name, InputSource::Bind, $name);
        }

        $locals = [];
        foreach ($statement->getLocalInputs() as $scope => $paths) {
            foreach ($paths as $path => $source) {
                $locals[$scope][$path] = self::local($path, $source);
            }
        }
        return new ParameterBindingPlan($inputs, $locals, $this->modifiers());
    }

    private static function local(string $path, InputSource $source): ParameterBinding
    {
        [$root, $member] = array_pad(explode('.', $path, 2), 2, null);
        $read = $member === null ? null : new PropertyRead($member, PropertyReadKind::Dynamic);
        return new ParameterBinding($path, $source, $root, read: $read);
    }
}
