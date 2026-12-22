<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Several discriminator values can select the same concrete map. */
final readonly class Discriminator
{
    /**
     * @param array<array-key, ResultMapIr> $cases All values in declaration order.
     * @param array<string, ResultMapIr> $targets Distinct maps indexed by ID.
     */
    public function __construct(
        public ResultMapIr $base,
        public string $column,
        public bool $useBase,
        public array $cases,
        public array $targets,
    ) {}

    /** @return list<ResultMapIr> */
    public function maps(): array
    {
        return [$this->base, ...array_values($this->targets)];
    }
}
