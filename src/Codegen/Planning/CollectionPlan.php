<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Mapper\MappedProperty;

/** @internal One construction and fill strategy for a mapped collection, including lazy reloads. */
final readonly class CollectionPlan
{
    /**
     * @param class-string $class
     * @param 'merge'|'add'|'set'|'offset' $writer
     */
    private function __construct(
        public string $class,
        public string $writer,
        public bool $byReference = false,
    ) {}

    public static function forRelation(ResultMapIr $owner, RelationMapIr $relation): ?self
    {
        $class = $relation->getCollectionClass();
        if ($class === null) {
            return null;
        }
        $property = $relation->getProperty();
        if (!class_exists($class)) {
            throw new PropertyPlanException($owner, $property, "Collection class not found: {$class}");
        }
        $type = new \ReflectionClass($class);
        if (!$type->isInstantiable() || $type->getConstructor()?->getNumberOfRequiredParameters() > 0) {
            throw new PropertyPlanException($owner, $property, "Collection must be constructible without arguments: {$class}");
        }
        foreach (['merge' => 1, 'add' => 1, 'set' => 2] as $writer => $arity) {
            $method = $type->hasMethod($writer) ? $type->getMethod($writer) : null;
            if ($method === null || !$method->isPublic()) {
                if ($type->hasMethod('__call')) {
                    return new self($class, $writer);
                }
                continue;
            }
            $error = MappedProperty::callError($type, $writer, $arity);
            if ($error !== null) {
                throw new PropertyPlanException($owner, $property, "Collection method {$class}::{$writer}() {$error}");
            }
            $byReference = PropertyAccessPlanner::byReference($method)
                || ($arity === 2 && PropertyAccessPlanner::byReference($method, 1));
            return new self($class, $writer, $byReference);
        }
        if ($type->implementsInterface(\ArrayAccess::class)) {
            return new self($class, 'offset');
        }
        throw new PropertyPlanException($owner, $property, "Unsupported collection class: {$class}");
    }
}
