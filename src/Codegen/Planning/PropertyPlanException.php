<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Source positions belong to the draft, not the compiled map. */
final class PropertyPlanException extends \RuntimeException
{
    public readonly string $kind;
    public readonly string $id;

    public function __construct(ResultMapIr|EmbeddableMapIr $map, public readonly string $property, string $message)
    {
        $this->kind = $map instanceof ResultMapIr ? 'resultMap' : 'embeddableMap';
        $this->id = $map->getId();
        parent::__construct("{$this->kind} '{$this->id}' property '{$property}': {$message}");
    }
}
