<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Mapper\MappedProperty;

/** @internal Reflect once per map. The renderer receives only immutable PHP-independent decisions. */
final class HydrationPlanner
{
    public static function forMapper(MapperIr $mapper): MapperObjectPlan
    {
        $results = $embedded = [];
        foreach ($mapper->getEmbeddableMaps() as $map) {
            $embedded[$map->getId()] = self::plan($mapper, $map, 'embeddableMap');
        }
        foreach ($mapper->getResultMaps() as $map) {
            $results[$map->getId()] = self::plan($mapper, $map, 'resultMap');
        }
        return new MapperObjectPlan($results, $embedded);
    }

    private static function plan(MapperIr $mapper, ResultMapIr|EmbeddableMapIr $map, string $kind): HydrationPlan
    {
        $type = ltrim($map->getType(), '\\');
        $class = class_exists($type) ? new \ReflectionClass($type) : null;
        $plain = $class !== null && !$class->hasMethod('__isset') && !$class->hasMethod('__get');
        $properties = [];
        $fields = $map->getFields();
        if ($map instanceof ResultMapIr) {
            $fields = [...$fields, ...$map->getEmbeddables()];
        }
        foreach ($fields as $member) {
            $property = $member->getProperty();
            $field = $member instanceof FieldMapIr ? $member : null;
            $read = $field?->getReadAccess() ?? $map->getReadAccess() ?? $mapper->getReadAccess();
            $write = $field?->getWriteAccess() ?? $map->getWriteAccess() ?? $mapper->getWriteAccess();
            $slot = $class === null ? null : MappedProperty::find($class, $property);
            $owner = $slot?->getDeclaringClass()->getName();
            $getter = $read === 'getter' ? GeneratedNames::getter($property, $field?->getGetter()) : null;
            $setter = $write === 'setter' ? GeneratedNames::setter($property, $field?->getSetter()) : null;
            $properties[$property] = new HydratedProperty(
                $getter,
                $plain && $field !== null && $read !== 'reflection' && $getter === null
                    && $slot?->isPublic() && !$slot->isStatic() && !$slot->hasHooks(),
                $setter,
                $owner !== $class?->getName() && ($slot?->isPrivate() || $slot?->isPrivateSet()),
                $slot?->isReadOnly() ? $owner : null,
                $field?->getKind() === FieldMapIr::KIND_ID && ($getter !== null || $setter !== null || $slot?->hasHooks()),
            );
        }

        $getters = ($map->getReadAccess() ?? $mapper->getReadAccess()) === 'getter';
        $mode = $map->getConstructorMode() ?? $mapper->getConstructorMode();
        if ($mode === null || $mode === 'none') {
            return new HydrationPlan(null, $properties, $getters);
        }
        try {
            if ($class === null) {
                throw new MappingException("Constructor mode requires existing class: {$type}");
            }
            $args = self::arguments($map, $class, $mode, $kind, $properties);
        } catch (MappingException $error) {
            throw $error->inDefinition($kind, $map->getId());
        }
        return new HydrationPlan($args, $properties, $getters);
    }

    /**
     * @param \ReflectionClass<object> $class
     * @param array<string, HydratedProperty> $properties
     * @return list<string>
     */
    private static function arguments(
        ResultMapIr|EmbeddableMapIr $map,
        \ReflectionClass $class,
        string $mode,
        string $kind,
        array $properties,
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
                if (!isset($properties[$name])) {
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
