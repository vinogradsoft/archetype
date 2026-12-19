<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Generator\GeneratedNames;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PropertyMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Mapper\MappedProperty;

/** @internal SQL reads may infer a getter. Snapshot reads follow MappedReadPlanner instead. */
final readonly class PropertyReadPlanner
{
    public function __construct(private MapperIr $mapper) {}

    public function plan(
        string $property,
        ?string $type,
        ?PropertyMapIr $propertyMap,
        ResultMapIr|EmbeddableMapIr|null $resultMap,
    ): PropertyRead {
        $field = $propertyMap?->getProperty($property);
        $mapped = $resultMap?->findField($property);
        $access = $propertyMap !== null
            ? $field?->getAccess() ?? $propertyMap->getAccess()
            : $mapped?->getReadAccess() ?? $resultMap?->getReadAccess()
                ?? ($resultMap !== null ? $this->mapper->getReadAccess() : null);
        $id = $propertyMap?->getId();
        $dynamic = static fn() => new PropertyRead($property, PropertyReadKind::Dynamic, mapId: $id, field: $field);
        if ($type === null || (!class_exists($type) && !interface_exists($type))) {
            return $dynamic();
        }

        $class = new \ReflectionClass($type);
        $getter = null;
        if ($access === 'method') {
            $getter = $field?->getMethod() ?? throw new \RuntimeException("Missing method for '{$property}'");
        } elseif ($access === 'getter') {
            $getter = $propertyMap === null ? GeneratedNames::getter($property, $mapped?->getGetter())
                : MappedProperty::getter($class, $property) ?? 'get' . ucfirst($property);
        } elseif ($access === null || $access === 'mixed' || $access === 'auto') {
            $getter = MappedProperty::getter($class, $property);
        }
        if ($getter !== null) {
            if (!MappedProperty::callableGetter($class, $getter)) {
                throw new \RuntimeException("Getter {$type}::{$getter}() must be public, non-static and callable without arguments");
            }
            return new PropertyRead($property, PropertyReadKind::Getter, $getter, $id, $field);
        }

        $slot = MappedProperty::find($class, $property);
        if ($slot === null) {
            if ($class->isInterface() || $class->hasMethod('__get') || $class->hasMethod('__call')
                || self::allowsDynamicProperties($class)) {
                return $dynamic();
            }
            throw new \RuntimeException("Unknown property '{$property}' on {$type}");
        }
        if ($slot->isStatic() || ($access === 'property' && !$slot->isPublic())
            || ($slot->isVirtual() && !$slot->hasHook(\PropertyHookType::Get))) {
            throw new \RuntimeException("Cannot read instance property {$type}::\${$property}");
        }
        $kind = $slot->isPublic() && $access !== 'reflection'
            ? PropertyReadKind::Property : PropertyReadKind::Reflection;
        return new PropertyRead($property, $kind, mapId: $id, field: $field);
    }

    /** @param \ReflectionClass<object> $class */
    private static function allowsDynamicProperties(\ReflectionClass $class): bool
    {
        do {
            if ($class->getAttributes(\AllowDynamicProperties::class) !== []) {
                return true;
            }
            $class = $class->getParentClass();
        } while ($class !== false);
        return false;
    }
}
