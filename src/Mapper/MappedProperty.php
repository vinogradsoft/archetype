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

    /** @param \ReflectionClass<object> $class */
    public static function callableGetter(\ReflectionClass $class, string $name): bool
    {
        if (!$class->hasMethod($name)) {
            return $class->hasMethod('__call');
        }
        $method = $class->getMethod($name);
        return $method->isPublic() && !$method->isStatic() && $method->getNumberOfRequiredParameters() === 0;
    }

    /** @param \ReflectionClass<object> $class */
    public static function getter(\ReflectionClass $class, string $property): ?string
    {
        $suffix = ucfirst($property);
        $default = 'get' . $suffix;
        // A declared isX() takes precedence over a synthetic getX().
        foreach ([$default, 'is' . $suffix] as $method) {
            if ($class->hasMethod($method) && self::callableGetter($class, $method)) {
                return $method;
            }
        }
        return !$class->hasMethod($default) && $class->hasMethod('__call') ? $default : null;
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
