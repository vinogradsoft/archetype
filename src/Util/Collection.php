<?php
declare(strict_types=1);

namespace Archetype\Util;

use Closure;
use Countable;
use Generator;
use IteratorAggregate;

/** @extends IteratorAggregate<array-key, object> */
interface Collection extends Countable, IteratorAggregate
{

    /**
     * @param object $value
     * @return bool
     */
    public function contains(object $value): bool;

    /**
     * @param object $value
     * @return int|string|bool
     */
    public function getKeyOf(object $value): int|string|bool;

    /** @return list<array-key> */
    public function keys(): array;

    /**
     * @param int|string $key
     * @return mixed
     */
    public function get(int|string $key): mixed;

    /**
     * @param int|string $key
     * @param object $value
     * @return void
     */
    public function set(int|string $key, object $value): void;

    /**
     * @param Closure $callable
     * @return void
     */
    public function each(Closure $callable): void;

    /**
     * @param Closure $comparator
     * @return void
     */
    public function sort(Closure $comparator): void;

    /**
     * @param object $value
     * @return void
     */
    public function add(object $value): void;

    /**
     * @param array<array-key, object> $values
     * @return void
     */
    public function merge(array $values): void;

    /**
     * @param int|string $index
     * @return mixed
     */
    public function remove(int|string $index): mixed;

    /**
     * @param Closure $predicate
     * @return void
     */
    public function removeIf(Closure $predicate): void;

    /**
     * @return void
     */
    public function clear(): void;

    /**
     * @return bool
     */
    public function isEmpty(): bool;

    /**
     * @param Closure $predicate
     * @return Generator
     */
    public function getGenerator(Closure $predicate): Generator;

}