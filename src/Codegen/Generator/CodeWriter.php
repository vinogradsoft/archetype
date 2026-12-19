<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

final class CodeWriter
{
    /** @var list<string> */
    private array $lines = [];
    private int $indentLevel = 0;

    public function __construct(
        private readonly int $indentSize = 4,
        private readonly int $baseIndent = 0
    ) {}

    /** @param string[] $lines */
    public static function fromLines(array $lines, int $baseIndent = 0): string
    {
        $writer = new self(baseIndent: $baseIndent);
        $writer->addLines($lines);
        return $writer->toString();
    }

    public function line(string $line = ''): void
    {
        if ($line === '') {
            $this->lines[] = '';
            return;
        }
        $prefix = str_repeat(' ', $this->baseIndent + $this->indentLevel * $this->indentSize);
        $this->lines[] = $prefix . $line;
    }

    public function blank(): void
    {
        $this->lines[] = '';
    }

    public function indent(callable $callback): void
    {
        $this->indentLevel++;
        $callback($this);
        $this->indentLevel--;
    }

    /** @param string[] $lines */
    public function addLines(array $lines): void
    {
        foreach ($lines as $line) {
            $this->line($line);
        }
    }

    public function raw(string $code): void
    {
        $lines = explode("\n", $code);
        foreach ($lines as $line) {
            $this->lines[] = $line;
        }
    }

    public function addBlock(string $block, int $blankLinesBefore = 0): void
    {
        for ($i = 0; $i < $blankLinesBefore; $i++) {
            $this->blank();
        }
        $trimmed = rtrim($block, "\n");
        if ($trimmed === '') {
            return;
        }
        $this->raw($trimmed);
    }

    /** @return string[] */
    public function toLines(): array
    {
        return $this->lines;
    }

    public function toString(): string
    {
        return implode("\n", $this->lines);
    }
}
