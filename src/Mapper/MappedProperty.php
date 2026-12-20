<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/** @internal Resolve the closest declared property for hydration, binding and rollback. */
final class MappedProperty
{
    /**
     * A private parent property is invisible to reflection on the child.
     * @param \ReflectionClass<object> $class
     */
    public static function find(\ReflectionClass $class, string $name): ?\ReflectionProperty
    {
        do {
            if ($class->hasProperty($name)) {
                return $class->getProperty($name);
            }
            $class = $class->getParentClass();
        } while ($class !== false);
        return null;
    }

    /**
     * Null means a valid call or one deferred to a concrete implementation or __call.
     * @param \ReflectionClass<object> $class
     */
    public static function callError(
        \ReflectionClass $class,
        string $name,
        int $arguments,
        bool $bound = false,
        bool $allowDynamic = true,
    ): ?string {
        if (!$class->hasMethod($name)) {
            return $allowDynamic && ($class->isInterface() || $class->hasMethod('__call')) ? null : 'does not exist';
        }
        $method = $class->getMethod($name);
        $visible = $method->isPublic()
            || ($bound && (!$method->isPrivate() || $method->getDeclaringClass()->getName() === $class->getName()));
        if (!$visible) {
            if ($allowDynamic && $class->hasMethod('__call')) {
                return null;
            }
            return $bound ? "is not accessible from {$class->getName()}" : 'must be public';
        }
        if ($method->isStatic()) {
            return 'must be an instance method';
        }
        if ($method->getNumberOfRequiredParameters() > $arguments
            || (!$method->isVariadic() && $method->getNumberOfParameters() < $arguments)) {
            return $arguments === 0 ? 'must be callable without arguments' : 'must accept one argument';
        }
        return null;
    }

    public static function readable(\ReflectionProperty $slot): bool
    {
        return !$slot->isStatic() && (!$slot->isVirtual() || $slot->hasHook(\PropertyHookType::Get));
    }

    /** @param \ReflectionClass<object> $class */
    public static function getter(\ReflectionClass $class, string $property): ?string
    {
        $suffix = ucfirst($property);
        $default = 'get' . $suffix;
        // A declared isX() takes precedence over a synthetic getX().
        foreach ([$default, 'is' . $suffix] as $method) {
            if ($class->hasMethod($method) && self::callError($class, $method, 0, allowDynamic: false) === null) {
                return $method;
            }
        }
        return $class->hasMethod('__call') && self::callError($class, $default, 0) === null ? $default : null;
    }

    /** @param \ReflectionClass<object> $class */
    public static function allowsDynamicProperties(\ReflectionClass $class): bool
    {
        do {
            if ($class->getAttributes(\AllowDynamicProperties::class) !== []) {
                return true;
            }
            $class = $class->getParentClass();
        } while ($class !== false);
        return false;
    }

    /** A typed property without a default cannot be restored by assigning null. */
    public static function uninitialize(object $target, \ReflectionProperty $property): void
    {
        $unset = \Closure::bind(
            static function (object $object, string $name): void {
                unset($object->{$name});
            },
            null,
            $property->getDeclaringClass()->getName()
        );
        $unset($target, $property->getName());
    }
}
