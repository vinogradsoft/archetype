<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Mapper\MappedProperty;

/** @internal Choose a reversible key assignment before emitting any INSERT code. */
final class InsertKeyPlanner
{
    /** @return array{setter: ?string, rollbackGetter: ?string, verify: bool} */
    public static function plan(
        GeneratorContext $context,
        MapperIr $mapper,
        ?ResultMapIr $map,
        string $type,
        string $property,
        bool $hydrate
    ): array {
        $field = $map?->findField($property);
        $access = $hydrate
            ? ($field?->getWriteAccess() ?? $map?->getWriteAccess() ?? $mapper->getWriteAccess())
            : ($map?->getAssignAccess() ?? $mapper->getAssignAccess());
        $owner = new \ReflectionClass($type);
        $setter = null;
        if ($access === 'setter') {
            $setter = $context->setterName($property, $field?->getSetter());
            self::requireAccessor($owner, $setter, 1);
        }
        $slot = MappedProperty::find($owner, $property);
        if ($slot !== null) {
            if ($slot->isReadOnly() || $slot->isStatic()) {
                throw new \RuntimeException("Insert key {$type}::{$property} must be a mutable instance property");
            }
            if (!$slot->isVirtual()) {
                if ($slot->hasHooks() && !$slot->hasDefaultValue()) {
                    throw new \RuntimeException("Insert key {$type}::{$property} with property hooks requires a default value for rollback");
                }
                $read = $field?->getReadAccess() ?? $map?->getReadAccess() ?? $mapper->getReadAccess();
                return [
                    'setter' => $setter,
                    'rollbackGetter' => null,
                    'verify' => $setter !== null || $slot->hasHooks() || $read === 'getter',
                ];
            }
        }
        if ($setter === null) {
            throw new \RuntimeException("Missing reversible insert key property {$type}::{$property}");
        }
        $getter = $context->getterName($property, $field?->getGetter());
        self::requireAccessor($owner, $getter, 0);
        $read = $owner->getMethod($getter)->getReturnType();
        $write = $owner->getMethod($setter)->getParameters()[0]->getType();
        if ($read?->allowsNull() && $write !== null && !$write->allowsNull()) {
            throw new \RuntimeException("Insert key setter {$type}::{$setter} cannot restore a null key");
        }
        return ['setter' => $setter, 'rollbackGetter' => $getter, 'verify' => true];
    }

    /** @param \ReflectionClass<object> $owner */
    private static function requireAccessor(\ReflectionClass $owner, string $name, int $arguments): void
    {
        $method = $owner->hasMethod($name) ? $owner->getMethod($name) : null;
        if ($method === null || !$method->isPublic() || $method->isStatic()
            || $method->getNumberOfRequiredParameters() > $arguments || $method->getNumberOfParameters() < $arguments) {
            throw new \RuntimeException("Invalid insert key accessor {$owner->getName()}::{$name}");
        }
    }
}
