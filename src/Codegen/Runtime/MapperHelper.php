<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

final class MapperHelper
{
    /** @var array<string, array<string, \Closure>> */
    private static array $keySetters = [];
    /** @var array<string, array<string, \Closure>> */
    private static array $keyReaders = [];

    public static function assignKey(object $obj, string $property, mixed $value): void
    {
        $class = $obj::class;
        $setters = self::$keySetters[$class] ?? null;
        if ($setters === null || !isset($setters[$property])) {
            $setter = \Closure::bind(
                static function (object $target, mixed $val) use ($property): void {
                    $target->{$property} = $val;
                },
                null,
                $class
            );
            self::$keySetters[$class][$property] = $setter;
        } else {
            $setter = $setters[$property];
        }
        $setter($obj, $value);
    }

    public static function readKey(object $obj, string $property): mixed
    {
        $class = $obj::class;
        $readers = self::$keyReaders[$class] ?? null;
        if ($readers === null || !isset($readers[$property])) {
            $getter = \Closure::bind(
                static function (object $target) use ($property): mixed {
                    return $target->{$property} ?? null;
                },
                null,
                $class
            );
            self::$keyReaders[$class][$property] = $getter;
        } else {
            $getter = $readers[$property];
        }
        return $getter($obj);
    }

    /**
     * @param string[] $columns
     */
    public static function buildKey(array $row, array $columns, string $prefix): ?string
    {
        if ($columns === []) {
            return null;
        }
        $parts = [];
        foreach ($columns as $column) {
            $key = $prefix . $column;
            if (!array_key_exists($key, $row)) {
                return null;
            }
            $value = $row[$key];
            if ($value === null || $value === '' || $value === 0) {
                return null;
            }
            $parts[] = (string)$value;
        }
        return implode('|', $parts);
    }

    /**
     * @param string[] $columns
     */
    public static function rowHasAnyValue(array $row, array $columns, string $prefix): bool
    {
        foreach ($columns as $column) {
            $key = $prefix . $column;
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                return true;
            }
        }
        return false;
    }
}
