<?php
declare(strict_types=1);

namespace Archetype\Cache;

/** @internal Return each raw row with the address of its original argument, before hydration. */
final class CollectionBatch
{
    /**
     * @param array<array-key, array<string, mixed>> $owners Encoded addresses or unique slots for opaque bindings.
     * @param \Closure(list<array<string, mixed>>): iterable<array<string, mixed>> $select
     * @return \Generator<array-key, array<string, mixed>>
     */
    public static function positioned(
        array $owners, int $size, string $position, \Closure $select, string $relation,
    ): \Generator {
        // Keep driver bindings (including streams) in their own invocation. Never probe or retry.
        $chunk = [];
        foreach ($owners as $address => $args) {
            if (is_int($address) || array_any($args, static fn(mixed $part): bool => is_array($part))) {
                yield from self::positions([$address => $args], $position, $select, $relation);
                continue;
            }
            $chunk[$address] = $args;
            if (count($chunk) === $size) {
                yield from self::positions($chunk, $position, $select, $relation);
                $chunk = [];
            }
        }
        if ($chunk !== []) {
            yield from self::positions($chunk, $position, $select, $relation);
        }
    }

    /**
     * @param array<array-key, array<string, mixed>> $chunk
     * @param \Closure(list<array<string, mixed>>): iterable<array<string, mixed>> $select
     * @return \Generator<array-key, array<string, mixed>>
     */
    private static function positions(array $chunk, string $position, \Closure $select, string $relation): \Generator
    {
        $addresses = array_keys($chunk);
        foreach ($select(array_values($chunk)) as $row) {
            $index = self::integer($row, $position, $relation);
            if (!isset($addresses[$index])) {
                throw new \UnexpectedValueException("{$relation}: Batch position '{$position}' outside the current chunk");
            }
            unset($row[$position]);
            yield $addresses[$index] => $row;
        }
    }

    /**
     * @param positive-int $size
     * @param array<string, array<string, int>> $owners
     * @param list<string> $columns Physical result aliases in argument order.
     * @param \Closure(list<array<string, int>>): iterable<array<string, mixed>> $select
     * @return \Generator<string, array<string, mixed>>
     */
    public static function integers(
        array $owners, int $size, array $columns, \Closure $select, string $relation,
    ): \Generator {
        foreach (array_chunk($owners, $size, true) as $chunk) {
            $addresses = [];
            $scalar = count($columns) === 1;
            foreach ($chunk as $address => $args) {
                $index = $scalar ? reset($args) : serialize(array_values($args));
                $addresses[$index] = $address;
            }
            foreach ($select(array_values($chunk)) as $row) {
                if ($scalar) {
                    $index = self::integer($row, $columns[0], $relation);
                } else {
                    $parts = [];
                    foreach ($columns as $column) {
                        $parts[] = self::integer($row, $column, $relation);
                    }
                    $index = serialize($parts);
                }
                if (!isset($addresses[$index])) {
                    throw new \UnexpectedValueException("{$relation}: Unexpected exactInteger key outside the current chunk");
                }
                yield $addresses[$index] => $row;
            }
        }
    }

    /** @param array<string, mixed> $row */
    private static function integer(array $row, string $column, string $relation): int
    {
        $value = $row[$column] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && (string)(int)$value === $value) {
            return (int)$value;
        }
        throw new \UnexpectedValueException("{$relation}: Missing or invalid integer batch column '{$column}'");
    }
}
