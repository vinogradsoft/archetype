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
     * A snapshot reader can use ?? null for both an uninitialized slot and an explicit null.
     * Keep the former absent until the application actually assigns it.
     *
     * @param array<string, mixed> $values
     * @param array<string, true> $loaded
     * @return array<string, mixed>
     */
    public static function initializedValues(object $entity, array $values, array $loaded): array
    {
        foreach ($values as $property => $value) {
            if ($value === null && !isset($loaded[$property]) && self::slot($entity, $property)?->isInitialized($entity) === false) {
                unset($values[$property]);
            }
        }
        return $values;
    }

    /**
     * A setter for a missing column can also assign a scalar we were asked to skip.
     * Restore the original backing value without running a second application setter.
     *
     * @param array<string, true> $properties
     * @return \Closure():void
     */
    public static function preserve(object $entity, array $properties): \Closure
    {
        $saved = [];
        foreach ($properties as $property => $_) {
            $slot = self::slot($entity, $property);
            if ($slot === null || !$slot->isInitialized($entity)) {
                continue;
            }
            $value = $slot->getRawValue($entity);
            if (is_scalar($value) || $value === null) {
                $saved[] = [$slot, $value];
            }
        }
        return static function () use ($entity, $saved): void {
            foreach ($saved as [$slot, $value]) {
                if (!$slot->isInitialized($entity) || $slot->getRawValue($entity) !== $value) {
                    $slot->setRawValue($entity, $value);
                }
            }
        };
    }

    /**
     * @param list<string> $properties Unmapped fields a constructor, setter or hook can initialize.
     * @param array<string, true> $loaded
     */
    public function remember(object $entity, array $properties, array $loaded): void
    {
        $initial = $this->initial[$entity] ?? [];
        foreach ($properties as $property) {
            if (isset($loaded[$property])) {
                continue;
            }
            // A later setter can also reset a constructor override to the PHP default.
            unset($initial[$property]);
            $slot = self::slot($entity, $property);
            if ($slot === null || !$slot->isInitialized($entity)) {
                continue;
            }
            $value = $slot->getRawValue($entity);
            if (($slot->hasDefaultValue() && $value === $slot->getDefaultValue()) || (!is_scalar($value) && $value !== null)) {
                continue;
            }
            $initial[$property] = $value;
        }
        if ($initial !== []) {
            $this->initial ??= new \WeakMap();
            $this->initial[$entity] = $initial;
        } elseif (isset($this->initial[$entity])) {
            unset($this->initial[$entity]);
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
