<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

use Archetype\Mapper\MappedProperty;

final class PropertyAccessHelper
{
    /** @var array<string, array{kind: string, name?: string, slot?: \ReflectionProperty}> */
    private static array $accessPlanCache = [];
    /** @var array<string, object> */
    private static array $converterCache = [];

    /**
     * @param array<string, array{type:string, access:string, properties:array<string, array{access:?string, method:?string, converter:?string, cast:?string}>}> $maps
     * @param array<string, string> $typeIndex
     */
    public static function readProperty(
        mixed $value,
        string $prop,
        ?string $mapId,
        array $maps,
        array $typeIndex
    ): mixed {
        if (is_array($value)) {
            if (!array_key_exists($prop, $value)) {
                return null;
            }
            return $value[$prop];
        }
        if (!is_object($value)) {
            throw new \RuntimeException("Cannot read property '{$prop}' from non-object");
        }

        if ($mapId === null) {
            $mapId = $typeIndex[$value::class] ?? null;
        }
        if ($mapId === null) {
            return self::readPropertyWithAccess($value, $prop, 'auto', null);
        }
        $map = $maps[$mapId] ?? null;
        if ($map === null) {
            throw new \RuntimeException("Unknown propertyMap: {$mapId}");
        }
        $access = $map['access'];
        $method = null;
        $converter = null;
        $cast = null;
        if (isset($map['properties'][$prop])) {
            $meta = $map['properties'][$prop];
            $access = $meta['access'] ?? $access;
            $method = $meta['method'] ?? null;
            $converter = $meta['converter'] ?? null;
            $cast = $meta['cast'] ?? null;
        }
        $value = self::readPropertyWithAccess($value, $prop, $access, $method);
        if ($converter !== null) {
            $value = self::convertValue($converter, $value);
        }
        if ($cast !== null) {
            $value = ResultMapHelper::castValue($value, $cast);
        }
        return $value;
    }

    private static function readPropertyWithAccess(object $obj, string $prop, string $access, ?string $method): mixed
    {
        $plan = self::resolveAccessPlan($obj, $prop, $access, $method);
        $kind = $plan['kind'];
        if ($kind === 'method') {
            return $obj->{$plan['name']}();
        }
        if ($kind === 'property') {
            return $obj->{$prop};
        }
        if ($kind === 'reflection') {
            return $plan['slot']->getValue($obj);
        }
        if ($kind === 'dynamic') {
            // Only the lookup strategy is shared. Each instance has its own fields.
            if (!property_exists($obj, $prop)) {
                throw new \RuntimeException("Property '{$prop}' not found on " . $obj::class);
            }
            return $obj->{$prop};
        }
        throw new \RuntimeException("Cannot read property '{$prop}' with access '{$access}'");
    }

    /**
     * @return array{kind:string, name?:string, slot?:\ReflectionProperty}
     */
    private static function resolveAccessPlan(object $obj, string $prop, string $access, ?string $method): array
    {
        $class = $obj::class;
        $key = $class . '|' . $prop . '|' . $access . '|' . ($method ?? '');
        $plan = self::$accessPlanCache[$key] ?? null;
        if ($plan !== null) {
            return $plan;
        }
        $plan = ['kind' => 'missing'];
        if ($access === 'method') {
            if ($method !== null && is_callable([$obj, $method])) {
                $plan = ['kind' => 'method', 'name' => $method];
            }
        } elseif ($access === 'getter' || $access === 'auto') {
            $getter = self::resolveGetter($obj, $prop);
            if ($getter !== null) {
                $plan = ['kind' => 'method', 'name' => $getter];
            }
        }
        if ($plan['kind'] === 'missing' && in_array($access, ['property', 'reflection', 'auto'], true)) {
            $slot = MappedProperty::find(new \ReflectionClass($class), $prop);
            $plan = match (true) {
                $slot === null => ['kind' => 'dynamic'],
                $slot->isStatic() => ['kind' => 'missing'],
                $access !== 'reflection' && $slot->isPublic() => ['kind' => 'property'],
                $access === 'property' => ['kind' => 'missing'],
                default => ['kind' => 'reflection', 'slot' => $slot],
            };
        }
        self::$accessPlanCache[$key] = $plan;
        return $plan;
    }

    private static function resolveGetter(object $obj, string $prop): ?string
    {
        $suffix = ucfirst($prop);
        $getter = 'get' . $suffix;
        if (is_callable([$obj, $getter])) {
            return $getter;
        }
        $is = 'is' . $suffix;
        if (is_callable([$obj, $is])) {
            return $is;
        }
        return null;
    }

    private static function convertValue(string $class, mixed $value): mixed
    {
        $converter = self::$converterCache[$class] ?? null;
        if ($converter === null) {
            $converter = new $class();
            self::$converterCache[$class] = $converter;
        }
        return $converter->to($value);
    }
}
