<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

use Archetype\Mapper\DefaultPropertyMap;
use Archetype\Mapper\MappedProperty;

/**
 * @phpstan-type AccessPlan \ReflectionMethod|\ReflectionProperty|array{magic:string}|'property'|'dynamic'|'missing'
 */
final class PropertyAccessHelper
{
    /** @var array<string, AccessPlan> */
    private static array $accessPlanCache = [];
    /** @var array<string, \Closure> */
    private static array $converterCache = [];

    /**
     * @param literal-string $prop
     * @param array<string, array{access:string, properties:array<string, array{access:?string, method:?string, converter:?string, cast:?string}>}> $maps Default maps keyed by lowercase class or interface name.
     */
    public static function readProperty(mixed $value, string $prop, array $maps = []): mixed
    {
        if (is_array($value)) {
            if (!array_key_exists($prop, $value)) {
                throw new \RuntimeException("Key '{$prop}' not found on array");
            }
            return $value[$prop];
        }
        if (!is_object($value)) {
            throw new \RuntimeException("Cannot read property '{$prop}' from non-object");
        }

        $map = DefaultPropertyMap::forType($value::class, $maps);
        if ($map === null) {
            return self::readObject($value, $prop, 'auto');
        }
        $field = $map['properties'][$prop] ?? null;
        $value = self::readObject($value, $prop, $field['access'] ?? $map['access'], $field['method'] ?? null);
        return match (true) {
            isset($field['converter']) => self::convertValue($field['converter'], $value),
            isset($field['cast']) => ResultMapHelper::castValue($value, $field['cast']),
            default => $value,
        };
    }

    /** @param literal-string $prop */
    public static function readDeclared(object $obj, string $prop): mixed
    {
        return self::readObject($obj, $prop, 'reflection');
    }

    /** @param literal-string $prop */
    public static function readObject(object $obj, string $prop, string $access, ?string $method = null): mixed
    {
        $plan = self::resolveAccessPlan($obj, $prop, $access, $method);
        if ($plan instanceof \ReflectionMethod) {
            return $plan->invoke($obj);
        }
        if ($plan instanceof \ReflectionProperty) {
            return $plan->getValue($obj);
        }
        if ($plan === 'property') {
            return $obj->{$prop};
        }
        if ($plan === 'dynamic') {
            // Only the lookup strategy is shared. Each instance has its own fields.
            if (!property_exists($obj, $prop) && !method_exists($obj, '__get')) {
                throw new \RuntimeException("Property '{$prop}' not found on " . $obj::class);
            }
            return $obj->{$prop};
        }
        if (is_array($plan)) {
            $getter = [$obj, $plan['magic']];
            if (is_callable($getter)) {
                return $getter();
            }
        }
        throw new \RuntimeException("Cannot read property '{$prop}' with access '{$access}'");
    }

    /** @return AccessPlan */
    private static function resolveAccessPlan(
        object $obj, string $prop, string $access, ?string $method,
    ): \ReflectionMethod|\ReflectionProperty|array|string
    {
        $class = $obj::class;
        $key = $class . '|' . $prop . '|' . $access . '|' . ($method ?? '');
        $plan = self::$accessPlanCache[$key] ?? null;
        if ($plan !== null) {
            return $plan;
        }
        $type = new \ReflectionClass($class);
        $getter = match ($access) {
            'method' => $method !== null && MappedProperty::callError($type, $method, 0) === null ? $method : null,
            'getter', 'auto' => MappedProperty::getter($type, $prop),
            default => null,
        };
        $plan = 'missing';
        if ($getter !== null) {
            $declared = $type->hasMethod($getter) ? $type->getMethod($getter) : null;
            $plan = $declared?->isPublic() === true ? $declared : ['magic' => $getter];
        } elseif (in_array($access, ['property', 'reflection', 'auto'], true)) {
            $slot = MappedProperty::find($type, $prop);
            $plan = match (true) {
                $slot === null => 'dynamic',
                $slot->isStatic() => 'missing',
                $access !== 'reflection' && $slot->isPublic() => 'property',
                $access === 'property' => 'missing',
                default => $slot,
            };
        }
        self::$accessPlanCache[$key] = $plan;
        return $plan;
    }

    public static function convertValue(string $class, mixed $value): mixed
    {
        $convert = self::$converterCache[$class] ??= self::writeConverter($class);
        return $convert($value);
    }

    private static function writeConverter(string $class): \Closure
    {
        $converter = new $class();
        if (!is_callable([$converter, 'to'])) {
            throw new \Error("Converter {$class}::to() is not callable.");
        }
        return $converter->to(...);
    }
}
