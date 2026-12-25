<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

use Archetype\Database\TransactionHookExecutor;
use Archetype\Mapper\IdentityKey;
use Archetype\Mapper\MappedProperty;

final class MapperHelper
{
    /** @var array<string, array<string, \Closure>> */
    private static array $keySetters = [];
    /** @var array<string, array<string, \Closure>> */
    private static array $keyReaders = [];

    /**
     * @internal Capture a backed key immediately before an INSERT assigns it.
     * @param literal-string $property
     */
    public static function trackKeyProperty(TransactionHookExecutor $tx, object $target, string $property): void
    {
        $slot = MappedProperty::find(new \ReflectionClass($target), $property)
            ?? throw new \LogicException('Missing insert key property ' . $target::class . '::' . $property);
        if ($slot->isInitialized($target)) {
            $previous = $slot->getRawValue($target);
            $tx->addAfterRollbackCallback(static fn() => $slot->setRawValue($target, $previous));
            return;
        }
        $tx->addAfterRollbackCallback(static fn() => MappedProperty::uninitialize($target, $slot->getDeclaringClass(), $property));
    }

    /** @param literal-string $property */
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
                self::propertyScope($obj, $property)
            );
            self::$keySetters[$class][$property] = $setter;
        } else {
            $setter = $setters[$property];
        }
        $setter($obj, $value);
    }

    /** @param literal-string $property */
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
                self::propertyScope($obj, $property)
            );
            self::$keyReaders[$class][$property] = $getter;
        } else {
            $getter = $readers[$property];
        }
        return $getter($obj);
    }

    /** @return class-string|null */
    private static function propertyScope(object $obj, string $property): ?string
    {
        $type = new \ReflectionClass($obj);
        $scope = MappedProperty::find($type, $property)?->getDeclaringClass() ?? $type;
        return MappedProperty::bindingScope($scope);
    }

    /**
     * @param array<string, mixed> $row
     * @param string[] $columns
     */
    public static function buildKey(array $row, array $columns, string $prefix): ?string
    {
        $parts = [];
        foreach ($columns as $column) {
            $parts[] = $row[$prefix . $column] ?? null;
        }
        return IdentityKey::columns($parts);
    }

    /**
     * @param string[] $columns
     * @param array<string, mixed> $row
     */
    public static function rowHasAnyValue(array $row, array $columns, string $prefix): bool
    {
        foreach ($columns as $column) {
            $key = $prefix . $column;
            if (!array_key_exists($key, $row)) {
                throw new \RuntimeException('Missing column: ' . $key);
            }
            if ($row[$key] !== null) {
                return true;
            }
        }
        return false;
    }
}
