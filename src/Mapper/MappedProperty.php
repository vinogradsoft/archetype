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
