<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

final class ResultMapHelper
{
    /** @var array<string, object> */
    private static array $converterCache = [];

    private static function describeValueForException(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return 'bool';
        }
        if (is_int($value)) {
            return 'int';
        }
        if (is_float($value)) {
            return 'float';
        }
        if (is_string($value)) {
            return 'string(len=' . strlen($value) . ')';
        }
        if (is_array($value)) {
            return 'array(len=' . count($value) . ')';
        }
        if (is_object($value)) {
            return 'object(' . $value::class . ')';
        }
        if (is_resource($value)) {
            return 'resource(' . get_resource_type($value) . ')';
        }
        return gettype($value);
    }

    public static function convertValue(string $class, mixed $value): mixed
    {
        $converter = self::$converterCache[$class] ?? null;
        if ($converter === null) {
            $converter = new $class();
            self::$converterCache[$class] = $converter;
        }
        if (is_callable([$converter, 'from'])) {
            return $converter->from($value);
        }
        if (is_callable([$converter, 'to'])) {
            return $converter->to($value);
        }
        throw new \RuntimeException("Converter '{$class}' must define from() or to()");
    }

    public static function castValue(mixed $value, string $cast): mixed
    {
        if (str_starts_with($cast, 'strict:')) {
            $type = substr($cast, strlen('strict:'));
            return self::castStrict($value, $type);
        }
        if (str_starts_with($cast, 'enum:')) {
            $spec = ltrim(substr($cast, strlen('enum:')), '\\');
            if ($spec === '') {
                throw new \RuntimeException('Enum cast requires class name');
            }
            $parts = explode('::', $spec, 2);
            $class = $parts[0];
            $method = $parts[1] ?? null;
            if ($class === '') {
                throw new \RuntimeException('Enum cast requires class name');
            }
            $fqcn = '\\' . $class;
            if (!enum_exists($fqcn)) {
                throw new \RuntimeException("Enum '{$class}' not found for cast");
            }
            if ($method !== null && $method !== '') {
                if (!is_callable([$fqcn, $method])) {
                    throw new \RuntimeException("Enum '{$class}' does not support cast method '{$method}'");
                }
                return $fqcn::$method($value);
            }
            if (!is_subclass_of($fqcn, \BackedEnum::class)) {
                throw new \RuntimeException("Enum '{$class}' is not backed; specify cast method");
            }
            /** @var class-string<\BackedEnum> $fqcn */
            return $fqcn::from($value);
        }
        if (str_starts_with($cast, 'class:')) {
            $spec = ltrim(substr($cast, strlen('class:')), '\\');
            if ($spec === '') {
                throw new \RuntimeException('Class cast requires class name');
            }
            $parts = explode('::', $spec, 2);
            $class = $parts[0];
            $method = $parts[1] ?? null;
            if ($class === '') {
                throw new \RuntimeException('Class cast requires class name');
            }
            $fqcn = '\\' . $class;
            if (!class_exists($fqcn)) {
                throw new \RuntimeException("Class '{$class}' not found for cast");
            }
            if ($method !== null && $method !== '') {
                if (!is_callable([$fqcn, $method])) {
                    throw new \RuntimeException("Class '{$class}' does not support cast method '{$method}'");
                }
                return $fqcn::$method($value);
            }
            return new $fqcn($value);
        }
        return match ($cast) {
            'int' => (int)$value,
            'float' => (float)$value,
            'string' => (string)$value,
            'bool' => (bool)$value,
            default => $value,
        };
    }

    private static function castStrict(mixed $value, string $type): mixed
    {
        return match ($type) {
            'int' => self::castStrictInt($value),
            'float' => self::castStrictFloat($value),
            'string' => self::castStrictString($value),
            'bool' => self::castStrictBool($value),
            default => $value,
        };
    }

    private static function castStrictInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A-?[0-9]+\z/', $value) === 1) {
            $number = (int)$value;
            // PHP clamps out-of-range decimal strings to the closest integer limit.
            if (ltrim((string)$number, '-0') === ltrim($value, '-0')) {
                return $number;
            }
        }
        // The upper bound is exclusive. PHP_INT_MAX itself can round up to 2^63 as a double.
        if (is_float($value) && $value >= PHP_INT_MIN && $value < -(float)PHP_INT_MIN && floor($value) === $value) {
            return (int)$value;
        }
        throw new \RuntimeException('Strict int cast failed for value: ' . self::describeValueForException($value));
    }

    private static function castStrictFloat(mixed $value): float
    {
        if (is_float($value) && is_finite($value)) {
            return $value;
        }
        if (is_int($value) && abs($value) <= 9007199254740992.0) {
            return (float)$value;
        }
        if (is_int($value) || (is_string($value) && is_numeric($value))) {
            $number = (float)$value;
            if (is_finite($number) && self::preservesFloatMagnitude((string)$value, $number)) {
                return $number;
            }
        }
        throw new \RuntimeException('Strict float cast failed for value: ' . self::describeValueForException($value));
    }

    private static function preservesFloatMagnitude(string $value, float $number): bool
    {
        if ($number === 0.0) {
            // An exponent can be non-zero even when the significand is zero.
            return strpbrk(substr($value, 0, strcspn($value, 'eE')), '123456789') === false;
        }
        // Beyond 2^53 adjacent integers can round to the same double.
        if (abs($number) >= 9007199254740992.0 && strpbrk($value, '.Ee') === false) {
            return sprintf('%.0F', abs($number)) === ltrim(trim($value), '+-0');
        }
        return true;
    }

    private static function castStrictString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        throw new \RuntimeException('Strict string cast failed for value: ' . self::describeValueForException($value));
    }

    private static function castStrictBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && ($value === 0 || $value === 1)) {
            return (bool)$value;
        }
        if (is_string($value)) {
            $lower = strtolower($value);
            if ($lower === '0' || $lower === '1') {
                return $lower === '1';
            }
            if ($lower === 'true') {
                return true;
            }
            if ($lower === 'false') {
                return false;
            }
        }
        throw new \RuntimeException('Strict bool cast failed for value: ' . self::describeValueForException($value));
    }
}
