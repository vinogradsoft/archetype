<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Php\PhpMethodSignature;
use Archetype\Mapper\MappedProperty;

/** @internal Resolve PHP proxy requirements only when all mapping inputs have been collected. */
final class LazyRelationPlanner
{
    public static function plan(
        RelationQuery $query,
        ?PropertyAssignment $backref,
    ): LazyRelationPlan {
        $target = $query->target ?? throw new \LogicException('Lazy relation has no target');
        $property = $query->property;
        $collection = $query->relation->getKind() === RelationMapIr::KIND_COLLECTION;
        $base = $collection ? $query->relation->getCollectionClass() : $target->getType();
        $proxy = GeneratedNames::lazyClass($query->parent->getType(), $property);
        try {
            if ($base === null) {
                throw new \RuntimeException("Lazy collection '{$property}' missing collectionClass");
            }
            if (!class_exists($base)) {
                throw new \RuntimeException("Lazy target class not found: {$base}");
            }
            $class = new \ReflectionClass($base);
            if ($class->isFinal() || $class->isAbstract() || $class->isReadOnly() || strcasecmp($class->name, $proxy) === 0) {
                throw new \RuntimeException("Lazy target must be an extensible, concrete, non-readonly class: {$base}");
            }
            if (!$collection) {
                $fields = [...$target->getFields(), ...$target->getEmbeddables()];
                $properties = array_map(static fn($field): string => $field->getProperty(), $fields);
                if ($backref !== null) {
                    $properties[] = $backref->property;
                }
                foreach ($properties as $name) {
                    if (MappedProperty::find($class, $name)?->isReadOnly()) {
                        throw new \RuntimeException("Cannot reload readonly property {$base}::\${$name} after rollback");
                    }
                }
            }
            foreach (['__lazyCreate', '__lazyInit', '__lazyLoad'] as $name) {
                if ($class->hasMethod($name)) {
                    throw new \RuntimeException("Lazy target declares reserved method {$base}::{$name}()");
                }
            }
            foreach (['__lazyLoader', '__lazyParams', '__lazyParent', $collection ? '__lazyStarted' : '__lazyRef'] as $name) {
                if ($class->hasProperty($name)) {
                    throw new \RuntimeException("Lazy target declares reserved property {$base}::$" . $name);
                }
            }

            $reset = $collection ? self::reset($class) : null;
            $methods = [];
            foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isStatic() || str_starts_with($method->name, '__')) {
                    continue;
                }
                if ($method->isFinal()) {
                    throw new \RuntimeException("Cannot intercept final lazy method {$base}::{$method->name}()");
                }
                $methods[] = new PhpMethodSignature($method);
            }
            return new LazyRelationPlan(
                $query, $backref, $target, $base, $proxy, GeneratedNames::lazyLoader($property), $reset, $methods,
            );
        } catch (\ReflectionException|\RuntimeException $error) {
            $path = RelationQuery::key($query->parent, $query->relation);
            throw new StatementPlanException(
                $query->select,
                "Lazy relation '{$path}' via '{$query->select->id}': " . $error->getMessage(), $error,
            );
        }
    }

    /** @param \ReflectionClass<object> $class */
    private static function reset(\ReflectionClass $class): LazyCollectionReset
    {
        if (is_a($class->name, \ArrayObject::class, true)) {
            return LazyCollectionReset::ExchangeArray;
        }
        $clear = $class->hasMethod('clear') ? $class->getMethod('clear') : null;
        if ($clear === null || !$clear->isPublic() || $clear->isStatic() || $clear->getNumberOfRequiredParameters() !== 0) {
            throw new \RuntimeException("Lazy collection {$class->name} must extend ArrayObject or provide public clear() for reloads");
        }
        return LazyCollectionReset::Clear;
    }
}
