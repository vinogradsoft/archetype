<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\FieldMapIr;

/** @internal The reference supplies the prefix and the target supplies the field. */
final readonly class EmbeddedColumn
{
    public function __construct(public EmbeddedMapping $embedded, public FieldMapIr $field) {}
}
