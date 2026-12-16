<?php
declare(strict_types=1);

namespace Archetype\Mapper;

class IdentityMap
{

    /** @var array<array-key, object> */
    private array $map = [];

    /**
     * @param string|int|object $pk
     * @param object $entity
     * @return void
     */
    public function add(string|int|object $pk, object $entity): void
    {
        $this->map[$this->normalizeKey($pk)] = $entity;
    }

    /**
     * @param string|int|object $pk
     * @return mixed
     */
    public function get(string|int|object $pk): mixed
    {
        return $this->map[$this->normalizeKey($pk)] ?? null;
    }

    /**
     * @param string|int|object $pk
     * @return void
     */
    public function remove(string|int|object $pk): void
    {
        unset($this->map[$this->normalizeKey($pk)]);
    }

    /**
     * @param string|int|object $pk
     * @return bool
     */
    public function contains(string|int|object $pk): bool
    {
        return array_key_exists($this->normalizeKey($pk), $this->map);
    }

    /**
     * @return void
     */
    public function clear(): void
    {
        $this->map = [];
    }

    /**
     * @param string|int|object $pk
     * @return string|int
     */
    private function normalizeKey(string|int|object $pk): string|int
    {
        if (!is_object($pk)) {
            return $pk;
        }
        if (!method_exists($pk, 'toAssociatedId')) {
            throw new \RuntimeException('Identity key object must implement toAssociatedId().');
        }
        $value = $pk->toAssociatedId();
        if (!is_string($value) && !is_int($value)) {
            throw new \RuntimeException('Identity key must be string or int.');
        }
        return $value;
    }

}
