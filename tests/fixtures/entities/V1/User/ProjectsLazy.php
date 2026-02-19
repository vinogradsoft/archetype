<?php
declare(strict_types=1);

namespace Archetype\V1\User;

use Archetype\Util\ArrayList;
use Closure;
use Generator;
use Traversable;

class ProjectsLazy extends ArrayList
{

    protected UserMapper|null $mapper;
    protected int|null $predicate;

    /**
     * @inheritDoc
     */
    public function contains(object $value): bool
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        return parent::contains($value);
    }

    /**
     * @inheritDoc
     */
    public function getKeyOf(object $value): int|string|bool
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        return parent::getKeyOf($value);
    }

    /**
     * @inheritDoc
     */
    public function keys(): array
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        return parent::keys();
    }

    /**
     * @inheritDoc
     */
    public function get(int|string $key): ?object
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        return parent::get($key);
    }

    /**
     * @inheritDoc
     */
    public function set(int|string $key, object $value): void
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        parent::set($key, $value);
    }

    /**
     * @inheritDoc
     */
    public function each(Closure $callable): void
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        parent::each($callable);
    }

    /**
     * @inheritDoc
     */
    public function sort(Closure $comparator): void
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        parent::sort($comparator);
    }

    /**
     * @inheritDoc
     */
    public function add(object $value): void
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        parent::add($value);
    }

    /**
     * @inheritDoc
     */
    public function merge(array $values): void
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        parent::merge($values);
    }

    /**
     * @inheritDoc
     */
    public function remove(int|string $index): ?object
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        return parent::remove($index);
    }

    /**
     * @inheritDoc
     */
    public function removeIf(Closure $predicate): void
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        parent::removeIf($predicate);
    }

    /**
     * @inheritDoc
     */
    public function clear(): void
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        parent::clear();
    }

    /**
     * @inheritDoc
     */
    public function isEmpty(): bool
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        return parent::isEmpty();
    }

    /**
     * @inheritDoc
     */
    public function getGenerator(Closure $predicate): Generator
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        yield parent::getGenerator($predicate);
    }

    /**
     * @inheritDoc
     */
    public function getIterator(): Traversable
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        return parent::getIterator();
    }

    /**
     * @inheritDoc
     */
    public function count(): int
    {
        $this->mapper?->loadProjects($this, $this->predicate);
        return parent::count();
    }

}