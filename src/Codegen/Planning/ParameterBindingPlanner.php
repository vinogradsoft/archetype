<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\Sql\InputSource;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\ParameterReferences;

/** @internal Plan property reads for resolved method arguments. */
final readonly class ParameterBindingPlanner
{
    private PropertyReadPlanner $reads;

    public function __construct(private MapperIr $mapper)
    {
        $this->reads = new PropertyReadPlanner($mapper);
    }

    public function plan(StatementIr $statement, ParameterReferences $references): ParameterBindingPlan
    {
        $signature = $statement->getMethodSignature();
        if ($signature === null && $statement->queryModifiers() !== []) {
            $kind = array_key_first($statement->queryModifiers());
            throw new StatementPlanException(
                $statement, ucfirst($kind) . " requires interface method for {$statement->getId()}",
            );
        }
        $write = $statement->getWriteMapId();
        $writeMap = $write !== null ? $this->mapper->getWriteMap($write) : null;
        $columns = WriteMapColumnPlanner::plan($this->mapper, $writeMap);
        $writeParam = $statement->getWriteParam();
        $inputs = [];
        foreach ($references->paths as $path => [$root, $token]) {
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
        return new ParameterBindingPlan($inputs, $locals, $references->modifiers);
    }

    private static function local(string $path, InputSource $source): ParameterBinding
    {
        [$root, $member] = array_pad(explode('.', $path, 2), 2, null);
        $read = $member === null ? null : new PropertyRead($member, PropertyReadKind::Dynamic);
        return new ParameterBinding($path, $source, $root, read: $read);
    }
}
