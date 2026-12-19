<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\MappingException;

/** @internal One case-insensitive symbol table per generated class. */
final class MethodTable
{
    /** @var array<string, string> */
    private array $origins = [];

    public function __construct(private readonly string $surface) {}

    public function register(string $origin, string ...$names): void
    {
        foreach ($names as $name) {
            $key = strtolower($name);
            $label = "'{$name}' ({$origin})";
            if (isset($this->origins[$key])) {
                throw new MappingException(
                    "Generated {$this->surface} method name collision (case-insensitive): "
                    . "{$this->origins[$key]} and {$label}"
                );
            }
            $this->origins[$key] = $label;
        }
    }
}
