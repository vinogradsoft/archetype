<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\EmbeddedMapping;
use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\ScalarType;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\MappingException;
use Archetype\Mapper\MappedProperty;

/** @internal Reflect once per map. The renderer receives only immutable PHP-independent decisions. */
final class HydrationPlanner
{
    /**
     * @param array<string, CompiledSelect|CompiledDml> $statements
     * @param array<string, LazyRelationPlan> $lazy
     */
    public static function forMapper(
        LinkedMapping $linked,
        MapperWritePlan $writes,
        array $statements,
        array $lazy,
    ): MapperObjectPlan {
        $mapper = $linked->mapper;
        $targets = new HydrationTargets($linked, $statements, $lazy);
        $reads = new MappedReads($linked, $writes, $statements);
        $results = $embedded = $untracked = [];
        foreach ($mapper->getEmbeddableMaps() as $id => $map) {
            $embedded[$id] = self::plan($mapper, $map, $reads, $targets);
        }
        foreach ($linked->resultColumns as $id => $columns) {
            $map = $columns->map;
            $results[$id] = self::plan($mapper, $map, $reads, $targets, $columns, $embedded);
            $tracked = $writes->operations[$id]->fields->properties;
            if (array_diff(array_keys($results[$id]->loaded), $map->getIdProperties(), $tracked) !== []) {
                $untracked[$id] = true;
            }
        }
        foreach ($linked->discriminators as $id => $discriminator) {
            foreach ($discriminator->targets as $target) {
                if (isset($untracked[$target->getId()])) {
                    $untracked[$id] = true;
                    break;
                }
            }
        }
        return new MapperObjectPlan($results, $embedded, $linked->discriminators, $untracked);
    }

    /**
     * @template T of ResultMapIr|EmbeddableMapIr
     * @param T $map
     * @param MapColumns<ResultMapIr>|null $columns
     * @param array<string, HydrationPlan<EmbeddableMapIr>> $values
     * @return HydrationPlan<T>
     */
    private static function plan(
        MapperIr $mapper,
        ResultMapIr|EmbeddableMapIr $map,
        MappedReads $required,
        HydrationTargets $targets,
        ?MapColumns $columns = null,
        array $values = [],
    ): HydrationPlan {
        $mapId = $map->getId();
        $reads = $columns === null ? ($required->embedded[$mapId] ?? []) : ($required->results[$mapId] ?? []);
        $build = $columns === null ? isset($targets->embedded[$mapId]) : isset($targets->build[$mapId]);
        $hydrateExisting = $columns !== null && isset($targets->hydrateExisting[$mapId]);
        $embedded = $columns->embedded ?? [];
        $access = new PropertyAccessPlanner($map);
        $class = $access->class;
        $constructor = self::constructor($mapper, $map, $class, $embedded);
        // Allocation is independent of the hydrator's scope. getConstructor() includes inherited constructors.
        $allocateWithReflection = $constructor === null && ($class === null || !$class->isUserDefined()
            || !$class->isInstantiable() || $class->getConstructor() !== null);
        $bindHydrator = $columns !== null && ($class === null || MappedProperty::bindingScope($class) !== null);
        $parameters = array_flip($constructor ?? []);
        $customWrite = false;
        $properties = $paths = [];
        $fields = $map->getFields();
        foreach ([...$fields, ...$embedded] as $member) {
            $property = $member instanceof EmbeddedMapping ? $member->property : $member->getProperty();
            $field = $member instanceof FieldMapIr ? $member : null;
            $slot = $class === null ? null : MappedProperty::find($class, $property);
            $owner = $slot?->getDeclaringClass()->getName();
            $write = PropertyAccessPlanner::field($mapper, $map, $property);
            $customWrite = $customWrite || $write->setter !== null || $slot?->hasHooks() || $slot === null;
            $privateParent = $write->setter === null && $owner !== $class?->getName()
                && ($slot?->isPrivate() || $slot?->isPrivateSet());
            $position = $parameters[$property] ?? null;
            $afterConstruction = $build && $position === null;
            if ($afterConstruction || $hydrateExisting) {
                // Builders and writes to private parent slots happen outside the hydrator's scope.
                $bound = $bindHydrator && !$privateParent && (!$afterConstruction || $constructor === null);
                $access->checkWrite($write, bound: $bound, slot: $slot);
            }
            $id = $field?->getKind() === FieldMapIr::KIND_ID;
            if (isset($reads[$property]) || $id) {
                $paths[$property] = $access->mappedRead(
                    $mapper, $property, $slot, $field,
                    alsoBound: $bindHydrator && $id && ($hydrateExisting || ($build && $constructor === null)),
                );
            }
            $properties[$property] = new HydratedProperty(
                $write->setter,
                $privateParent,
                $slot?->isReadOnly() ? $owner : null,
                $id && ($paths[$property]->method !== null || $write->setter !== null || $slot?->hasHooks()),
                ScalarType::tryFrom($field?->getCast() ?? ''),
            );
        }

        foreach (array_diff_key($reads, $properties) as $property => $_) {
            $slot = $class === null ? null : MappedProperty::find($class, $property);
            $paths[$property] = $access->mappedRead($mapper, $property, $slot);
        }
        if ($columns !== null) {
            foreach ($required->nested[$mapId] ?? [] as $path => $column) {
                $ref = $column->embedded;
                $root = $paths[$ref->property];
                $leaf = $values[$ref->target->getId()]->paths[$column->field->getProperty()];
                $paths[$path] = $root->withLeaf($leaf);
            }
        }
        $aliases = $columns?->names() ?? array_map(static fn(FieldMapIr $field): string => $field->getColumn(), $fields);
        $initial = [];
        if (($customWrite || $constructor !== null) && $columns !== null && ($build || $hydrateExisting) && $class !== null) {
            // Plain hydration leaves all other slots at their PHP defaults. A constructor or
            // setter may establish different initial values before the application sees the object.
            do {
                foreach ($class->getProperties() as $slot) {
                    $name = $slot->getName();
                    if (!$slot->isStatic() && !$slot->isVirtual() && !isset($properties[$name])) {
                        $initial[$name] = true;
                    }
                }
                $class = $class->getParentClass();
            } while ($class !== false);
        }
        // On reuse a setter can also touch a mapped property skipped because it was read earlier.
        // The constructor never runs on this path.
        $completion = $customWrite && $hydrateExisting && $map instanceof ResultMapIr
            ? array_values(array_diff(array_keys($initial + $properties), $map->getIdProperties()))
            : [];
        return new HydrationPlan(
            $map, $embedded, $aliases, $constructor, $allocateWithReflection, $bindHydrator, $properties, $paths,
            array_keys($initial), $completion,
        );
    }

    /**
     * @param \ReflectionClass<object>|null $class
     * @param array<string, EmbeddedMapping> $embedded
     * @return list<string>|null
     */
    private static function constructor(
        MapperIr $mapper,
        ResultMapIr|EmbeddableMapIr $map,
        ?\ReflectionClass $class,
        array $embedded,
    ): ?array {
        $mode = $map->getConstructorMode() ?? $mapper->getConstructorMode();
        if ($mode === null || $mode === 'none') {
            return null;
        }
        $kind = $map instanceof ResultMapIr ? 'resultMap' : 'embeddableMap';
        try {
            if ($class === null || $class->isInterface()) {
                throw new MappingException('Constructor mode requires existing class: ' . ltrim($map->getType(), '\\'));
            }
            return self::arguments($map, $class, $mode, $kind, $embedded);
        } catch (MappingException $error) {
            throw $error->inDefinition($kind, $map->getId());
        }
    }

    /**
     * @param \ReflectionClass<object> $class
     * @param array<string, EmbeddedMapping> $embedded
     * @return list<string>
     */
    private static function arguments(
        ResultMapIr|EmbeddableMapIr $map,
        \ReflectionClass $class,
        string $mode,
        string $kind,
        array $embedded,
    ): array {
        $type = $class->getName();
        $constructor = $class->getConstructor();
        if ($constructor === null) {
            if ($mode === 'auto') {
                return [];
            }
            throw new MappingException("Constructor not found for {$type}");
        }
        if (!$constructor->isPublic()) {
            throw new MappingException("Constructor is not public for {$type}");
        }
        $parameters = $constructor->getParameters();
        if ($mode === 'auto') {
            $args = [];
            foreach ($parameters as $param) {
                $name = $param->getName();
                if ($map->findField($name) === null && !isset($embedded[$name])) {
                    throw new MappingException("Constructor param '{$name}' not found in {$kind} '{$map->getId()}'");
                }
                $args[] = $name;
            }
            return $args;
        }
        $args = array_values($map->getConstructorArgs());
        if ($args === []) {
            throw new MappingException("Constructor explicit requires args for {$kind} '{$map->getId()}'");
        }
        if (count($args) > count($parameters)) {
            throw new MappingException("Constructor args exceed parameter count for {$type}");
        }
        foreach ($parameters as $index => $param) {
            if (!isset($args[$index]) && !$param->isOptional()) {
                throw new MappingException("Constructor args missing for {$type} (parameter '{$param->getName()}')");
            }
        }
        return $args;
    }
}
