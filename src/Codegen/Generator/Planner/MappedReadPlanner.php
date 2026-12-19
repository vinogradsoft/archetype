<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Mapper\MappedProperty;

/** @internal Plans reads of mapped state for identity, snapshots and writes. */
final class MappedReadPlanner
{
    /**
     * @return array{access: 'getter', getter: ?string}|array{access: 'property'|'reflection'}
     */
    public static function plan(
        MapperIr $mapper,
        ResultMapIr|EmbeddableMapIr $map,
        string $property,
        bool $typeKnown
    ): array {
        $field = $map->findField($property);
        $access = $field?->getReadAccess() ?? $map->getReadAccess() ?? $mapper->getReadAccess();
        if ($access === 'getter') {
            return ['access' => 'getter', 'getter' => $field?->getGetter()];
        }
        if ($typeKnown && $access !== 'reflection' && $field !== null && self::isPlainPublicProperty($map->getType(), $property)) {
            return ['access' => 'property'];
        }
        return ['access' => 'reflection'];
    }

    private static function isPlainPublicProperty(string $type, string $property): bool
    {
        if (!class_exists($type)) {
            return false;
        }
        $owner = new \ReflectionClass($type);
        if ($owner->hasMethod('__isset') || $owner->hasMethod('__get')) {
            return false;
        }
        $slot = MappedProperty::find($owner, $property);
        return $slot !== null && $slot->isPublic() && !$slot->isStatic() && $slot->getHooks() === [];
    }
}
