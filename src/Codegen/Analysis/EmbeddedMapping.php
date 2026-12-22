<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\EmbeddableRefIr;
use Archetype\Codegen\Ir\WriteEmbeddableIr;

/** @internal One use of a value object. The same target can occur under several prefixes. */
final readonly class EmbeddedMapping
{
    public string $property;
    public string $prefix;

    public function __construct(
        public EmbeddableRefIr|WriteEmbeddableIr $reference,
        public EmbeddableMapIr $target,
    ) {
        $this->property = $reference->getProperty();
        $this->prefix = $reference->getColumnPrefix() ?? '';
    }
}
