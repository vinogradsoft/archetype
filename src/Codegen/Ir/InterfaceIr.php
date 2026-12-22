<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final readonly class InterfaceIr
{
    /**
     * @param class-string $name
     * @param array<string, MethodSignatureIr> $methods Includes inherited methods in declaration order.
     */
    public function __construct(
        public string $name,
        public array $methods,
    ) {}
}
