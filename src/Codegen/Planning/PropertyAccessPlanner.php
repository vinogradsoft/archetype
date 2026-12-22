<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Mapper\MappedProperty;

/** @internal Resolve the operation's access policy before checking the actual PHP call site. */
final readonly class PropertyAccessPlanner
{
    /** @var \ReflectionClass<object>|null */
    public ?\ReflectionClass $class;
    private bool $plain;

    public function __construct(private ResultMapIr|EmbeddableMapIr $map)
    {
        $type = ltrim($map->getType(), '\\');
        $this->class = class_exists($type) || interface_exists($type, false) ? new \ReflectionClass($type) : null;
        $this->plain = $this->class !== null && !$this->class->hasMethod('__isset') && !$this->class->hasMethod('__get');
    }

    public static function readAccess(
        MapperIr $mapper,
        ResultMapIr|EmbeddableMapIr|null $map,
        ?FieldMapIr $field = null,
    ): ?string {
        return $field?->getReadAccess() ?? $map?->getReadAccess() ?? $mapper->getReadAccess();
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
        if ($method->isVariadic()) {
            $position = min($position, count($params) - 1);
        }
        return isset($params[$position]) && $params[$position]->isPassedByReference();
    }

    public function mappedRead(
        MapperIr $mapper,
        string $property,
        ?\ReflectionProperty $slot,
        ?FieldMapIr $field = null,
        bool $alsoBound = false,
    ): MappedPath {
        $mode = self::readAccess($mapper, $this->map, $field);
        $getter = $mode === 'getter' ? GeneratedNames::getter($property, $field?->getGetter()) : null;
        $this->checkRead($property, $getter, $slot);
        if ($alsoBound && $getter !== null) {
            // A non-public method inside the bound hydrator can take precedence over __call.
            $this->checkRead($property, $getter, $slot, bound: true);
        }
        $kind = match (true) {
            $getter !== null => PropertyReadKind::Getter,
            // A final owner can expose a relation or write-only key outside its read map.
            $this->plain && ($field !== null || $this->class?->isFinal()) && $mode !== 'reflection'
                && $slot?->isPublic() && !$slot->isStatic() && !$slot->hasHooks() => PropertyReadKind::Property,
            default => PropertyReadKind::Reflection,
        };
        return new MappedPath($this->map, $field, $property, $kind, $getter);
    }

    private function checkRead(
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
        if ($slot !== null && (!MappedProperty::readable($slot)
            || (!$slot->isPublic() && MappedProperty::bindingScope($slot->getDeclaringClass()) === null))) {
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
        $needsDeclaringScope = !$bound && (!$slot->isPublic() || $slot->isPrivateSet() || $slot->isProtectedSet());
        if ($slot->isStatic() || ($slot->isVirtual() && !$slot->hasHook(\PropertyHookType::Set))
            || ($needsDeclaringScope && MappedProperty::bindingScope($slot->getDeclaringClass()) === null)
            || ($mutable && $slot->isReadOnly())) {
            throw new PropertyPlanException($this->map, $property, "Cannot write instance property {$type}::\${$property}");
        }
    }
}
