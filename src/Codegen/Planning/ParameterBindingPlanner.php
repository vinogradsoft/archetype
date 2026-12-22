<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\Sql\InputSource;
use Archetype\Codegen\Linking\LinkedStatement;

/** @internal Plan property reads for resolved method arguments. */
final readonly class ParameterBindingPlanner
{
    private PropertyReadPlanner $reads;

    public function __construct(private MapperIr $mapper)
    {
        $this->reads = new PropertyReadPlanner($mapper);
    }

    public function plan(LinkedStatement $linked): ParameterBindingPlan
    {
        $statement = $linked->statement;
        $signature = $statement->signature;
        if ($signature === null && $statement->select !== null) {
            $modifiers = $statement->select->modifiers();
            if ($modifiers !== []) {
                $label = ucfirst(array_key_first($modifiers));
                throw new StatementPlanException($statement, "{$label} requires interface method for {$statement->id}");
            }
        }
        $writeMap = $linked->writeMap;
        $writeParam = $statement->write?->writeParam;
        $inputs = [];
        foreach ($linked->paths as $path => [$root, $token]) {
            $type = $signature->parameters[$root] ?? null;
            if ($token === null) {
                $inputs[$path] = new ParameterBinding($path, InputSource::Argument, $root, $type);
                continue;
            }
            if ($root === $statement->write?->bulkParam) {
                $inputs[$path] = self::local($path, InputSource::BulkItem);
                continue;
            }
            if ($type?->name === 'array') {
                $inputs[$path] = new ParameterBinding(
                    $path, InputSource::Argument, $root, $type, new PropertyRead($token, PropertyReadKind::ArrayKey),
                );
                continue;
            }

            $mapped = $root === $writeParam ? ($writeMap->properties[$token] ?? null) : null;
            $column = $mapped === null ? null : ($writeMap->nested[$mapped] ?? null);
            $property = $column->embedded->property ?? $mapped ?? $token;
            $owner = $type?->className();
            $mapId = $root === $writeParam ? $writeMap?->map->getPropertyMapId() : null;
            $mapId ??= $owner !== null ? ($this->mapper->defaultPropertyMapIds()[$owner] ?? null) : null;
            $map = $mapId !== null ? $this->mapper->getPropertyMap($mapId) : null;
            $result = $map === null && $owner !== null ? $this->mapper->findResultMapByType($owner) : null;
            $embedded = null;
            try {
                $read = $this->reads->plan($property, $owner, $map, $result);
            } catch (\RuntimeException $error) {
                if ($column !== null) {
                    throw PropertyPlanException::input($writeMap->map, $property, $statement, $path, $mapped, $error);
                }
                throw new StatementPlanException(
                    $statement, "Invalid input '{$path}' for '{$statement->id}': " . $error->getMessage(), $error,
                );
            }
            if ($column !== null) {
                $nested = $column->embedded->target;
                $child = $column->field->getProperty();
                try {
                    $embedded = $this->reads->plan($child, $nested->getType(), null, $nested);
                } catch (\RuntimeException $error) {
                    throw PropertyPlanException::input($nested, $child, $statement, $path, $mapped, $error);
                }
            }
            $inputs[$path] = new ParameterBinding($path, InputSource::Argument, $root, $type, $read, $embedded);
        }
        foreach ($statement->getParamOrder() as $name) {
            $inputs[$name] ??= new ParameterBinding($name, InputSource::Argument, $name, $signature->parameters[$name] ?? null);
        }
        foreach ($statement->inputs->bindNames as $name) {
            $inputs[$name] = new ParameterBinding($name, InputSource::Bind, $name);
        }

        $locals = [];
        foreach ($statement->inputs->localInputs as $scope => $paths) {
            foreach ($paths as $path => $source) {
                $locals[$scope][$path] = self::local($path, $source);
            }
        }
        return new ParameterBindingPlan($inputs, $locals, $linked->modifiers);
    }

    private static function local(string $path, InputSource $source): ParameterBinding
    {
        [$root, $member] = array_pad(explode('.', $path, 2), 2, null);
        $read = $member === null ? null : new PropertyRead($member, PropertyReadKind::Dynamic);
        return new ParameterBinding($path, $source, $root, read: $read);
    }
}
