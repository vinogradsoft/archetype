<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PropertyMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Mapper\MappedProperty;

/** @internal SQL reads may infer a getter. Snapshot reads follow the declared map access. */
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
            : ($resultMap === null ? null : PropertyAccessPlanner::readAccess($this->mapper, $resultMap, $mapped));
        $id = $propertyMap?->getId();
        $dynamic = static fn() => new PropertyRead(
            $property, PropertyReadKind::Dynamic, mapId: $id, field: $field,
            dynamicAccess: $propertyMap === null ? null : $access,
        );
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
            $error = MappedProperty::callError($class, $getter, 0);
            if ($error !== null) {
                throw new \RuntimeException("Getter {$type}::{$getter}() {$error}");
            }
            return new PropertyRead($property, PropertyReadKind::Getter, $getter, $id, $field);
        }

        $slot = MappedProperty::find($class, $property);
        if ($slot === null) {
            if ($class->isInterface() || $class->hasMethod('__get') || $class->hasMethod('__call')
                || MappedProperty::allowsDynamicProperties($class)) {
                return $dynamic();
            }
            throw new \RuntimeException("Unknown property '{$property}' on {$type}");
        }
        if (!MappedProperty::readable($slot) || ($access === 'property' && !$slot->isPublic())) {
            throw new \RuntimeException("Cannot read instance property {$type}::\${$property}");
        }
        $kind = $slot->isPublic() && $access !== 'reflection'
            ? PropertyReadKind::Property : PropertyReadKind::Reflection;
        return new PropertyRead(
            $property, $kind, mapId: $id, field: $field,
            mayInvokeHook: $slot->hasHooks() || $class->hasMethod('__get') || (!$class->isFinal() && !$slot->isFinal()),
        );
    }
}
