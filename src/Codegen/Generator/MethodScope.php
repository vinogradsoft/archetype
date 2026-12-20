<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

/** @internal One PHP variable namespace per generated method or closure, shared by all its blocks. */
final class MethodScope
{
    /** @var array<string, true> */
    private array $used;
    /** @var array<string, string> */
    private array $locals = [];

    /** @param string[] $reserved Parameter names, captures and other inputs, without the leading dollar. */
    public function __construct(array $reserved = [])
    {
        $this->used = array_fill_keys($reserved, true);
    }

    /** Fragments that share a value refer to it by the same role. */
    public function local(string $role): string
    {
        return $this->locals[$role] ??= $this->fresh($role);
    }

    /** Allocate an independent temporary and return its PHP expression. */
    public function fresh(string $name): string
    {
        while (isset($this->used[$name])) {
            $name = '_' . $name;
        }
        $this->used[$name] = true;
        return '$' . $name;
    }
}
