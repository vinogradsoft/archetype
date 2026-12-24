<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/** @internal Read backing values only for properties outside a generated snapshot reader. */
final class SnapshotProperties
{
    /** @var array<class-string, array<string, \ReflectionProperty|false>> */
    private static array $slots = [];

    /** @var \WeakMap<object, array<string, scalar|null>>|null Only overrides of declared PHP defaults. */
    private ?\WeakMap $initial = null;

    private static function slot(object $entity, string $property): ?\ReflectionProperty
    {
        $slot = self::$slots[$entity::class][$property] ?? null;
        if ($slot === null) {
            $slot = MappedProperty::find(new \ReflectionClass($entity), $property) ?? false;
            self::$slots[$entity::class][$property] = $slot;
        }
        if ($slot === false) {
            // Dynamic properties belong to the instance. Never reuse one on a different object.
            return property_exists($entity, $property) ? new \ReflectionProperty($entity, $property) : null;
        }
        return $slot->isStatic() || $slot->isVirtual() ? null : $slot;
    }

    /** A second mapper or a custom snapshot can include fields the original reader does not know. */
    public static function differs(object $entity, string $property, mixed $before): bool
    {
        $slot = self::slot($entity, $property);
        return $slot !== null && ($slot->isInitialized($entity) ? $slot->getRawValue($entity) : null) !== $before;
    }

    /**
     * @param list<string> $properties Unmapped fields a constructor, setter or hook can initialize.
     * @param array<string, true> $loaded
     */
    public function remember(object $entity, array $properties, array $loaded): void
    {
        foreach ($properties as $property) {
            $slot = self::slot($entity, $property);
            if (isset($loaded[$property]) || $slot === null || !$slot->isInitialized($entity)) {
                continue;
            }
            $value = $slot->getRawValue($entity);
            if (($slot->hasDefaultValue() && $value === $slot->getDefaultValue()) || (!is_scalar($value) && $value !== null)) {
                continue;
            }
            $this->initial ??= new \WeakMap();
            $this->initial[$entity] ??= [];
            $this->initial[$entity][$property] = $value;
        }
    }

    /**
     * @param array<string, true> $missing
     * @return array<string, true>
     */
    public function edits(object $entity, array $missing): array
    {
        $initial = $this->initial[$entity] ?? [];
        $edits = [];
        foreach ($missing as $property => $_) {
            $slot = self::slot($entity, $property);
            if ($slot === null || !$slot->isInitialized($entity)) {
                continue;
            }
            $value = $slot->getRawValue($entity);
            if (array_key_exists($property, $initial)) {
                $before = $initial[$property];
            } elseif ($slot->hasDefaultValue()) {
                $before = $slot->getDefaultValue();
            } else {
                // Assigning null to an uninitialized nullable scalar is observable. Leave relations alone.
                $type = $slot->getType();
                if (is_scalar($value) || ($value === null && $type instanceof \ReflectionNamedType
                    && in_array($type->getName(), ['int', 'string', 'float', 'bool'], true))) {
                    $edits[$property] = true;
                }
                continue;
            }
            if ($value !== $before && (is_scalar($value) || ($value === null && is_scalar($before)))) {
                $edits[$property] = true;
            }
        }
        return $edits;
    }
}
