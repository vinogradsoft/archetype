<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

final class PropertyAccessHelper
{
    private static array $accessPlanCache = [];
    private static array $reflectionReaders = [];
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
        $access = $map['access'] ?? 'auto';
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
            $value = self::castValue($value, $cast);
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
            return self::readReflectionProperty($obj, $prop);
        }
        throw new \RuntimeException("Cannot read property '{$prop}' with access '{$access}'");
    }

    /**
     * @return array{kind:string, name?:string}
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
        } elseif ($access === 'getter') {
            $getter = self::resolveGetter($obj, $prop);
            if ($getter !== null) {
                $plan = ['kind' => 'method', 'name' => $getter];
            }
        } elseif ($access === 'property') {
            if (self::isPublicProperty($obj, $prop)) {
                $plan = ['kind' => 'property'];
            }
        } elseif ($access === 'reflection') {
            $plan = ['kind' => 'reflection'];
        } elseif ($access === 'auto') {
            $getter = self::resolveGetter($obj, $prop);
            if ($getter !== null) {
                $plan = ['kind' => 'method', 'name' => $getter];
            } elseif (self::isPublicProperty($obj, $prop)) {
                $plan = ['kind' => 'property'];
            } else {
                $plan = ['kind' => 'reflection'];
            }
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

    private static function isPublicProperty(object $obj, string $prop): bool
    {
        if (!property_exists($obj, $prop)) {
            return false;
        }
        $ref = new \ReflectionProperty($obj::class, $prop);
        return $ref->isPublic();
    }

    private static function readReflectionProperty(object $obj, string $prop): mixed
    {
        if (!property_exists($obj, $prop)) {
            throw new \RuntimeException("Property '{$prop}' not found on " . $obj::class);
        }
        $class = $obj::class;
        $key = $class . ':' . $prop;
        $reader = self::$reflectionReaders[$key] ?? null;
        if ($reader === null) {
            $reader = \Closure::bind(
                static function (object $obj) use ($prop): mixed {
                    return $obj->{$prop};
                },
                null,
                $class
            );
            self::$reflectionReaders[$key] = $reader;
        }
        return $reader($obj);
    }

    private static function castValue(mixed $value, string $cast): mixed
    {
        return ResultMapHelper::castValue($value, $cast);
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
