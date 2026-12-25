<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Ir\Sql\SqlForeachNode;

/** @internal A bind is visible to later siblings in this block. Child blocks inherit a copy. */
final class SqlRenderScope
{
    /**
     * @param array<string, string> $variables
     * @param array<string, int> $items Scope declaring each visible item, including enclosing loops.
     */
    public function __construct(
        public readonly string $parts,
        public readonly string $bind,
        public readonly int $indent = 0,
        public readonly int $loop = 0,
        public readonly string $suffix = '',
        public array $variables = [],
        public readonly array $items = [],
    ) {}

    public function branch(): self
    {
        return new self($this->parts, $this->bind, $this->indent + 4, $this->loop, $this->suffix, $this->variables, $this->items);
    }

    public function clause(string $parts, string $bind): self
    {
        return new self($parts, $bind, $this->indent, $this->loop, $this->suffix, $this->variables, $this->items);
    }

    public function iteration(
        SqlForeachNode $node,
        string $parts,
        string $bind,
        string $counter,
        string $item,
        string $index,
    ): self {
        $variables = $this->variables;
        $variables[$node->getItem()] = $item;
        if ($node->getIndex() !== null) {
            $variables[$node->getIndex()] = $index;
        }
        // An outer item inside a nested loop uses the complete sequence of counters.
        $suffix = $this->suffix === '' ? $counter : $this->suffix . " . '_' . " . $counter;
        $items = $this->items;
        $items[$node->getItem()] = $node->scope;
        return new self($parts, $bind, $this->indent + 4, $node->scope, $suffix, $variables, $items);
    }
}
