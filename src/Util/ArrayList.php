<?php

namespace Archetype\Util;

use ArrayIterator;
use Closure;
use Generator;
use Traversable;

class ArrayList implements Collection
{

    /** @var array<array-key, object> */
    protected array $elements = [];

    /**
     * @inheritDoc
     */
    public function contains(object $value): bool
    {
        return !is_bool(array_search($value, $this->elements, true));
    }

    /**
     * @inheritDoc
     */
    public function getKeyOf(object $value): int|string|bool
    {
        return array_search($value, $this->elements, true);
    }

    /**
     * @inheritDoc
     */
    public function keys(): array
    {
        return array_keys($this->elements);
    }

    /**
     * @inheritDoc
     */
    public function get(int|string $key): ?object
    {
        return $this->elements[$key] ?? null;
    }

    /**
     * @inheritDoc
     */
    public function set(int|string $key, object $value): void
    {
        $this->elements[$key] = $value;
    }

    /**
     * @inheritDoc
     */
    public function each(Closure $callable): void
    {
        foreach ($this->elements as $key => $value) {
            $callable($key, $value);
        }
    }

    /**
     * @inheritDoc
     */
    public function sort(Closure $comparator): void
    {
        usort($this->elements, $comparator);
    }

    /**
     * @inheritDoc
     */
    public function add(object $value): void
    {
        $this->elements[] = $value;
    }

    /**
     * @inheritDoc
     */
    public function merge(array $values): void
    {
        $this->elements = array_merge($this->elements, $values);
    }

    /**
     * @inheritDoc
     */
    public function remove(int|string $index): ?object
    {
        if ($value = $this->elements[$index] ?? null) {
            unset($this->elements[$index]);
            return $value;
        }
        return null;
    }

    /**
     * @inheritDoc
     */
    public function removeIf(Closure $predicate): void
    {
        foreach ($this->elements as $key => $value) {
            if ($predicate($key, $value)) {
                $this->remove($key);
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function clear(): void
    {
        $this->elements = [];
    }

    /**
     * @inheritDoc
     */
    public function isEmpty(): bool
    {
        return empty($this->elements);
    }

    /**
     * @inheritDoc
     */
    public function getGenerator(Closure $predicate): Generator
    {
        foreach ($this->elements as $key => $value) {
            yield $predicate($key, $value);
        }
    }

    /**
     * @inheritDoc
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->elements);
    }

    /**
     * @inheritDoc
     */
    public function count(): int
    {
        return count($this->elements);
    }

}