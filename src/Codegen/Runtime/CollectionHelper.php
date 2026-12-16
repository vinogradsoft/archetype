<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

final class CollectionHelper
{
    /** @var array<string, \Closure> */
    private static array $writers = [];

    /**
     * @param array<array-key, mixed> $items
     * @return array<array-key, mixed>|object
     */
    public static function build(?string $class, array $items): array|object
    {
        if ($class === null) {
            return $items;
        }
        if (!class_exists($class)) {
            throw new \RuntimeException("Collection class not found: {$class}");
        }
        $collection = new $class();
        self::fill($collection, $items);
        return $collection;
    }

    /** @param array<array-key, mixed> $items */
    public static function fill(object $collection, array $items): void
    {
        if ($items === []) {
            return;
        }
        $class = $collection::class;
        $writer = self::$writers[$class] ??= self::resolveWriter($collection);
        $writer($collection, $items);
    }

    /**
     * @return \Closure(object, array<array-key, mixed>): void
     */
    private static function resolveWriter(object $collection): \Closure
    {
        if (is_callable([$collection, 'merge'])) {
            return static function (object $target, array $items): void {
                $target->merge($items);
            };
        }
        if (is_callable([$collection, 'add'])) {
            return static function (object $target, array $items): void {
                foreach ($items as $item) {
                    $target->add($item);
                }
            };
        }
        if (is_callable([$collection, 'set'])) {
            return static function (object $target, array $items): void {
                foreach ($items as $key => $item) {
                    $target->set($key, $item);
                }
            };
        }
        if ($collection instanceof \ArrayAccess) {
            return static function (object $target, array $items): void {
                foreach ($items as $key => $item) {
                    $target[$key] = $item;
                }
            };
        }
        $class = $collection::class;
        throw new \RuntimeException("Unsupported collection class: {$class}");
    }
}
