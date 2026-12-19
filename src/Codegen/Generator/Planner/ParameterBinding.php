<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\SignatureTypeIr;
use Archetype\Codegen\Ir\Sql\InputSource;

/** @internal One lexical reference and the reads needed to obtain its SQL value. */
final readonly class ParameterBinding
{
    public function __construct(
        public string $path,
        public InputSource $source,
        public string $root,
        public ?SignatureTypeIr $type = null,
        public ?PropertyRead $read = null,
        public ?PropertyRead $embedded = null,
    ) {}

    public function property(): ?string
    {
        return $this->embedded === null ? $this->read?->property : $this->read->property . '.' . $this->embedded->property;
    }
}
