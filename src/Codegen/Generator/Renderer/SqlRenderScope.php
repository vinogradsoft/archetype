<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Ir\Sql\SqlForeachNode;

/** @internal A bind is visible to later siblings in this block. Child blocks inherit a copy. */
final class SqlRenderScope
{
    /** @param array<string, string> $variables */
    public function __construct(
        public readonly string $parts = '$parts',
        public readonly string $bind = '$bind',
        public readonly int $indent = 0,
        public readonly int $loop = 0,
        public readonly string $suffix = '',
        public array $variables = [],
    ) {}

    public function branch(): self
    {
        return new self($this->parts, $this->bind, $this->indent + 4, $this->loop, $this->suffix, $this->variables);
    }

    public function clause(string $parts, string $bind): self
    {
        return new self($parts, $bind, $this->indent, $this->loop, $this->suffix, $this->variables);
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
        return new self($parts, $bind, $this->indent + 4, $node->scope, $suffix, $variables);
    }
}
