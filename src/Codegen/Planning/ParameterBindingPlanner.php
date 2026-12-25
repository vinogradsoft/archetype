<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\SignatureTypeIr;
use Archetype\Codegen\Ir\Sql\InputSource;
use Archetype\Codegen\Linking\LinkedStatement;
use Archetype\Mapper\DefaultPropertyMap;

/** @internal Plan property reads for resolved method arguments. */
final readonly class ParameterBindingPlanner
{
    private PropertyReadPlanner $reads;
    /** @var array<string, true> Fields that may be converted on an input whose class is unknown. */
    private array $dynamicConversions;

    public function __construct(private MapperIr $mapper)
    {
        $this->reads = new PropertyReadPlanner($mapper);
        $fields = [];
        foreach ($mapper->defaultPropertyMapIds() as $id) {
            foreach ($mapper->getPropertyMap($id)->getProperties() as $name => $field) {
                if ($field->hasConversion()) {
                    $fields[$name] = true;
                }
            }
        }
        $this->dynamicConversions = $fields;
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
        $types = $signature->parameters ?? [];
        if ($signature === null && $writeParam !== null) {
            $types[$writeParam] = new SignatureTypeIr($writeMap->type, allowsNull: false, builtin: false);
        }
        $inputs = [];
        foreach ($linked->paths as $path => [$root, $token]) {
            $type = $types[$root] ?? null;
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
            $embedded = null;
            try {
                $mapId ??= $owner === null ? null : DefaultPropertyMap::forType($owner, $this->mapper->defaultPropertyMapIds());
                $map = $mapId === null ? null : $this->mapper->getPropertyMap($mapId);
                $result = $map === null && $owner !== null ? $this->mapper->findResultMapByType($owner) : null;
                $read = $this->reads->plan($property, $owner, $map, $result);
            } catch (\RuntimeException $error) {
                if ($column !== null) {
                    throw PropertyPlanException::input($writeMap->map, $property, $statement, $path, $mapped, $error);
                }
                $context = in_array($path, $statement->insert->selectKey->inputs->params ?? [], true)
                    ? 'selectKey in insert ' : '';
                throw new StatementPlanException(
                    $statement, "Invalid input '{$path}' for {$context}'{$statement->id}': " . $error->getMessage(), $error,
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
            $inputs[$name] ??= new ParameterBinding($name, InputSource::Argument, $name, $types[$name] ?? null);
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
        $conversions = $this->mapper->defaultPropertyMapIds() === [] ? []
            : $this->sharedConversions($inputs, $statement->inputs->repeated);
        return new ParameterBindingPlan($inputs, $locals, $linked->modifiers, $conversions);
    }

    /**
     * A column alias and a property path can read the same field. Keep distinct SQL keys,
     * sharing the converted value only within the lifetime of the argument or current item.
     * @param array<string, ParameterBinding> $inputs
     * @param array<int, array<string, true>> $repeated
     * @return array<int, array<string, int>>
     */
    private function sharedConversions(array $inputs, array $repeated): array
    {
        $groups = $slots = [];
        $index = 0;
        foreach ($inputs as $path => $binding) {
            $read = $binding->read;
            if ($binding->source !== InputSource::Argument || $read === null) {
                continue;
            }
            $dynamic = $read->kind === PropertyReadKind::Dynamic && $read->mapId === null
                && isset($this->dynamicConversions[$read->property]);
            if ($dynamic || $read->field?->hasConversion()) {
                $groups[$binding->root . '.' . $read->property][] = $path;
            }
        }
        foreach ($groups as $paths) {
            if (count($paths) > 1 || isset($repeated[0][$paths[0]])) {
                ++$index;
                foreach ($paths as $path) {
                    $slots[0][$path] = $index;
                }
            }
        }
        unset($repeated[0]);
        foreach ($repeated as $scope => $items) {
            foreach ($items as $path => $_) {
                $property = explode('.', $path, 2)[1] ?? null;
                if ($property !== null && isset($this->dynamicConversions[$property])) {
                    $slots[$scope][$path] = ++$index;
                }
            }
        }
        return $slots;
    }

    private static function local(string $path, InputSource $source): ParameterBinding
    {
        [$root, $member] = array_pad(explode('.', $path, 2), 2, null);
        $read = $member === null ? null : new PropertyRead($member, PropertyReadKind::Dynamic);
        return new ParameterBinding($path, $source, $root, read: $read);
    }
}
