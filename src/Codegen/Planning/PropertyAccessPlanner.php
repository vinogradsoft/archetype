<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Mapper\MappedProperty;

/** @internal Resolve the operation's access policy before checking the actual PHP call site. */
final readonly class PropertyAccessPlanner
{
    /** @var \ReflectionClass<object>|null */
    public ?\ReflectionClass $class;

    public function __construct(private ResultMapIr|EmbeddableMapIr $map)
    {
        $type = ltrim($map->getType(), '\\');
        $this->class = class_exists($type) || interface_exists($type, false) ? new \ReflectionClass($type) : null;
    }

    public static function field(
        MapperIr $mapper,
        ResultMapIr|EmbeddableMapIr $map,
        string $property,
    ): PropertyAssignment {
        $field = $map->findField($property);
        $access = $field?->getWriteAccess() ?? $map->getWriteAccess() ?? $mapper->getWriteAccess();
        $setter = $access === 'setter' ? GeneratedNames::setter($property, $field?->getSetter()) : null;
        return self::write($map->getType(), $property, $setter);
    }

    /** Relations and separate keys follow assign, independently of field hydration. */
    public static function assignment(
        MapperIr $mapper,
        ?ResultMapIr $map,
        string $property,
        ?string $keyType = null,
    ): PropertyAssignment {
        $override = $keyType === null ? null : $map?->findField($property)?->getSetter();
        $access = $map?->getAssignAccess() ?? $mapper->getAssignAccess();
        $setter = $access === 'setter' ? GeneratedNames::setter($property, $override) : null;
        return self::write($keyType ?? $map?->getType(), $property, $setter);
    }

    private static function write(?string $type, string $property, ?string $setter): PropertyAssignment
    {
        $byReference = $type !== null && $setter !== null && method_exists($type, $setter)
            && self::byReference(new \ReflectionMethod($type, $setter));
        return new PropertyAssignment($property, $setter, $byReference);
    }

    public static function byReference(?\ReflectionMethod $method, int $position = 0): bool
    {
        if ($method === null) {
            return false;
        }
        $params = $method->getParameters();
        $param = $params[$position] ?? ($method->isVariadic() ? end($params) : null);
        return $param !== null && $param->isPassedByReference();
    }

    public function checkRead(
        string $property,
        ?string $getter,
        ?\ReflectionProperty $slot,
        bool $bound = false,
    ): void {
        $class = $this->class;
        if ($class === null) {
            return;
        }
        $type = $class->getName();
        if ($getter !== null) {
            $error = MappedProperty::callError($class, $getter, 0, $bound);
            if ($error !== null) {
                throw new PropertyPlanException($this->map, $property, "Getter {$type}::{$getter}() {$error}");
            }
            return;
        }
        if ($slot !== null && !MappedProperty::readable($slot)) {
            throw new PropertyPlanException($this->map, $property, "Cannot read instance property {$type}::\${$property}");
        }
    }

    public function checkWrite(
        PropertyAssignment $assignment,
        bool $bound = false,
        bool $mutable = false,
        ?\ReflectionProperty $slot = null,
    ): void {
        $property = $assignment->property;
        $setter = $assignment->setter;
        $class = $this->class;
        if ($class === null) {
            return;
        }
        $type = $class->getName();
        if ($setter !== null) {
            $error = MappedProperty::callError($class, $setter, 1, $bound);
            if ($error !== null) {
                throw new PropertyPlanException($this->map, $property, "Setter {$type}::{$setter}() {$error}");
            }
            return;
        }
        $slot ??= MappedProperty::find($class, $property);
        if ($slot === null) {
            if ($class->isInterface() || $class->hasMethod('__set') || MappedProperty::allowsDynamicProperties($class)) {
                return;
            }
            throw new PropertyPlanException($this->map, $property, "Unknown property {$type}::\${$property}");
        }
        if ($slot->isStatic() || ($slot->isVirtual() && !$slot->hasHook(\PropertyHookType::Set))
            || ($mutable && $slot->isReadOnly())) {
            throw new PropertyPlanException($this->map, $property, "Cannot write instance property {$type}::\${$property}");
        }
    }
}
