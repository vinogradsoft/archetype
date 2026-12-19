<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Mapper\MappedProperty;

/** @internal Choose a reversible key assignment before emitting any INSERT code. */
final class InsertKeyPlanner
{
    /** @return array<string, list<InsertKeyPlan>> Only statements that assign a key need a plan. */
    public static function forStatements(MapperIr $mapper): array
    {
        $keys = [];
        foreach ($mapper->getStatements() as $id => $statement) {
            $key = $statement->getSelectKey();
            $property = $key?->getKeyProperty();
            if ($statement->getReturning() === '*') {
                $mapId = $statement->getResultMapId();
                if ($statement->getAssignToParam() !== null && $mapId !== null) {
                    $map = $mapper->getResultMap($mapId);
                    foreach ($map->getIdProperties() as $idProperty) {
                        $keys[$id][] = self::forTarget($mapper, $statement, $map, $map->getType(), $idProperty, true);
                    }
                }
            } elseif ($property !== null && $key->getKeyParam() !== null) {
                $type = $key->getKeyParamType()
                    ?? throw new StatementPlanException($statement, "Missing key target type for {$id}");
                $keys[$id][] = self::forTarget($mapper, $statement, $mapper->findResultMapByType($type), $type, $property, false);
            }
        }
        return $keys;
    }

    public static function forGraph(MapperIr $mapper, ResultMapIr $map, StatementIr $first): ?InsertKeyPlan
    {
        if ($map->getIdStrategy() !== ResultMapIr::ID_STRATEGY_GENERATED || $first->getAssignToParam() !== null) {
            return null;
        }
        $property = $map->getIdProperties()[0];
        return $first->getSelectKey()?->getKeyProperty() === $property
            ? null
            : self::forTarget($mapper, $first, $map, $map->getType(), $property, false);
    }

    private static function forTarget(
        MapperIr $mapper,
        StatementIr $statement,
        ?ResultMapIr $map,
        string $type,
        string $property,
        bool $hydrate,
    ): InsertKeyPlan {
        try {
            return self::plan($mapper, $map, $type, $property, $hydrate);
        } catch (\RuntimeException|\ReflectionException $error) {
            throw new StatementPlanException($statement, $error->getMessage(), $error);
        }
    }

    public static function plan(
        MapperIr $mapper,
        ?ResultMapIr $map,
        string $type,
        string $property,
        bool $hydrate
    ): InsertKeyPlan {
        $field = $map?->findField($property);
        $access = $hydrate
            ? ($field?->getWriteAccess() ?? $map?->getWriteAccess() ?? $mapper->getWriteAccess())
            : ($map?->getAssignAccess() ?? $mapper->getAssignAccess());
        $owner = new \ReflectionClass($type);
        $setter = null;
        if ($access === 'setter') {
            $setter = GeneratedNames::setter($property, $field?->getSetter());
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
                return new InsertKeyPlan(
                    $property, $map, $setter, null,
                    $setter !== null || $slot->hasHooks() || $read === 'getter',
                );
            }
        }
        if ($setter === null) {
            throw new \RuntimeException("Missing reversible insert key property {$type}::{$property}");
        }
        $getter = GeneratedNames::getter($property, $field?->getGetter());
        self::requireAccessor($owner, $getter, 0);
        $read = $owner->getMethod($getter)->getReturnType();
        $write = $owner->getMethod($setter)->getParameters()[0]->getType();
        if ($read?->allowsNull() && $write !== null && !$write->allowsNull()) {
            throw new \RuntimeException("Insert key setter {$type}::{$setter} cannot restore a null key");
        }
        return new InsertKeyPlan($property, $map, $setter, $getter, true);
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
