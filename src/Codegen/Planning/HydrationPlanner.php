<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Php\GeneratedNames;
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
        $targets = new HydrationTargets($linked->discriminators, $statements, $lazy);
        $reads = new MappedReads($mapper, $writes, $statements);
        $results = $embedded = [];
        foreach ($mapper->getResultMaps() as $id => $map) {
            $results[$id] = self::plan(
                $mapper, $map, $reads->results[$id] ?? [], isset($targets->build[$id]), isset($targets->refresh[$id]),
            );
        }
        foreach ($mapper->getEmbeddableMaps() as $id => $map) {
            $embedded[$id] = self::plan($mapper, $map, $reads->embedded[$id] ?? [], isset($targets->embedded[$id]), false);
        }
        return new MapperObjectPlan($results, $embedded, $linked->discriminators);
    }

    /** @param array<string, true> $reads */
    private static function plan(
        MapperIr $mapper,
        ResultMapIr|EmbeddableMapIr $map,
        array $reads,
        bool $build,
        bool $refresh,
    ): HydrationPlan {
        $access = new PropertyAccessPlanner($map);
        $class = $access->class;
        $constructor = self::constructor($mapper, $map, $class);
        $plain = $class !== null && !$class->hasMethod('__isset') && !$class->hasMethod('__get');
        $parameters = array_flip($constructor ?? []);
        $properties = [];
        $fields = $map->getFields();
        if ($map instanceof ResultMapIr) {
            $fields = [...$fields, ...$map->getEmbeddables()];
        }
        foreach ($fields as $member) {
            $property = $member->getProperty();
            $field = $member instanceof FieldMapIr ? $member : null;
            $read = $field?->getReadAccess() ?? $map->getReadAccess() ?? $mapper->getReadAccess();
            $slot = $class === null ? null : MappedProperty::find($class, $property);
            $owner = $slot?->getDeclaringClass()->getName();
            $getter = $read === 'getter' ? GeneratedNames::getter($property, $field?->getGetter()) : null;
            $write = PropertyAccessPlanner::field($mapper, $map, $property);
            $position = $parameters[$property] ?? null;
            $afterConstruction = $build && $position === null;
            if ($afterConstruction || $refresh) {
                // Only the row hydrator is bound to the entity. Both builders call setters from outside.
                $public = $afterConstruction && ($constructor !== null || $map instanceof EmbeddableMapIr);
                $access->checkWrite($write, bound: !$public, slot: $slot);
            }
            if (isset($reads[$property])) {
                $access->checkRead($property, $getter, $slot);
            }
            $id = $field?->getKind() === FieldMapIr::KIND_ID;
            if ($id && $getter !== null && ($refresh || ($build && $constructor === null))) {
                // Inside the hydrator a non-public method can take precedence over __call.
                $access->checkRead($property, $getter, $slot, bound: true);
            }
            $preserve = $id && ($write->byReference
                || ($position !== null && PropertyAccessPlanner::byReference($class?->getConstructor(), $position)));
            $properties[$property] = new HydratedProperty(
                $getter,
                $plain && $field !== null && $read !== 'reflection' && $getter === null
                    && $slot?->isPublic() && !$slot->isStatic() && !$slot->hasHooks(),
                $write->setter,
                $owner !== $class?->getName() && ($slot?->isPrivate() || $slot?->isPrivateSet()),
                $slot?->isReadOnly() ? $owner : null,
                $id && ($getter !== null || $write->setter !== null || $slot?->hasHooks()),
                $preserve,
            );
        }

        $getters = ($map->getReadAccess() ?? $mapper->getReadAccess()) === 'getter';
        $additionalReads = [];
        foreach (array_diff_key($reads, $properties) as $property => $_) {
            $getter = $getters ? GeneratedNames::getter($property) : null;
            $slot = $class === null ? null : MappedProperty::find($class, $property);
            $access->checkRead($property, $getter, $slot);
            $additionalReads[$property] = $getter;
        }
        return new HydrationPlan($constructor, $properties, $additionalReads);
    }

    /**
     * @param \ReflectionClass<object>|null $class
     * @return list<string>|null
     */
    private static function constructor(
        MapperIr $mapper,
        ResultMapIr|EmbeddableMapIr $map,
        ?\ReflectionClass $class,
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
            return self::arguments($map, $class, $mode, $kind);
        } catch (MappingException $error) {
            throw $error->inDefinition($kind, $map->getId());
        }
    }

    /**
     * @param \ReflectionClass<object> $class
     * @return list<string>
     */
    private static function arguments(
        ResultMapIr|EmbeddableMapIr $map,
        \ReflectionClass $class,
        string $mode,
        string $kind,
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
                if ($map->findField($name) === null && !($map instanceof ResultMapIr && $map->findEmbeddable($name) !== null)) {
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
