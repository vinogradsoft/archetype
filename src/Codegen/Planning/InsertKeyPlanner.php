<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedStatement;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Mapper\MappedProperty;

/** @internal Choose a reversible key assignment before emitting any INSERT code. */
final class InsertKeyPlanner
{
    /** @return list<InsertKeyPlan> */
    public static function forStatement(MapperIr $mapper, LinkedStatement $linked): array
    {
        $statement = $linked->statement;
        $keys = [];
        $key = $statement->insert?->selectKey;
        $property = $key?->keyProperty;
        if ($statement->insert?->returning === '*') {
            $map = $linked->resultMap;
            if ($statement->insert->assignToParam !== null && $map !== null) {
                foreach ($map->getIdProperties() as $idProperty) {
                    $keys[] = self::forTarget($mapper, $statement, $map, $map->getType(), $idProperty, true);
                }
            }
        } elseif ($property !== null && $key->keyParam !== null) {
            $type = $key->keyParamType
                ?? throw new StatementPlanException($statement, "Missing key target type for {$statement->id}");
            $keys[] = self::forTarget($mapper, $statement, $mapper->findResultMapByType($type), $type, $property, false);
        }
        return $keys;
    }

    public static function forGraph(MapperIr $mapper, ResultMapIr $map, StatementIr $first): ?InsertKeyPlan
    {
        if ($map->getIdStrategy() !== ResultMapIr::ID_STRATEGY_GENERATED || $first->insert?->assignToParam !== null) {
            return null;
        }
        $property = $map->getIdProperties()[0];
        return $first->insert?->selectKey?->keyProperty === $property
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
        $assignment = $hydrate && $map !== null
            ? PropertyAccessPlanner::field($mapper, $map, $property)
            : PropertyAccessPlanner::assignment($mapper, $map, $property, keyType: $type);
        $owner = new \ReflectionClass($type);
        $slot = MappedProperty::find($owner, $property);
        $setter = $assignment->setter;
        $backed = $slot !== null && !$slot->isVirtual();
        // A backed key is restored via its slot. A virtual key needs a public method even on rollback.
        if ($setter !== null) {
            $error = MappedProperty::callError($owner, $setter, 1, bound: $hydrate && $backed, allowDynamic: $backed);
            if ($error !== null) {
                throw new \RuntimeException("Invalid insert key accessor {$type}::{$setter}() {$error}");
            }
        }
        if ($slot !== null) {
            if ($slot->isReadOnly() || $slot->isStatic()) {
                throw new \RuntimeException("Insert key {$type}::{$property} must be a mutable instance property");
            }
            if ($backed) {
                if ($slot->hasHooks() && !$slot->hasDefaultValue()) {
                    throw new \RuntimeException("Insert key {$type}::{$property} with property hooks requires a default value for rollback");
                }
                $read = $field?->getReadAccess() ?? $map?->getReadAccess() ?? $mapper->getReadAccess();
                return new InsertKeyPlan(
                    $assignment, $map, null,
                    $setter !== null || $slot->hasHooks() || $read === 'getter',
                );
            }
        }
        if ($setter === null) {
            throw new \RuntimeException("Missing reversible insert key property {$type}::{$property}");
        }
        $getter = GeneratedNames::getter($property, $field?->getGetter());
        $error = MappedProperty::callError($owner, $getter, 0, allowDynamic: false);
        if ($error !== null) {
            throw new \RuntimeException("Invalid insert key accessor {$type}::{$getter}() {$error}");
        }
        $read = $owner->getMethod($getter)->getReturnType();
        $write = $owner->getMethod($setter)->getParameters()[0]->getType();
        if ($read?->allowsNull() && $write !== null && !$write->allowsNull()) {
            throw new \RuntimeException("Insert key setter {$type}::{$setter} cannot restore a null key");
        }
        return new InsertKeyPlan($assignment, $map, $getter, true);
    }
}
