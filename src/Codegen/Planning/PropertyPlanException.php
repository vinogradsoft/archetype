<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;

/** @internal Source positions belong to the draft, not the compiled map. */
final class PropertyPlanException extends \RuntimeException
{
    public readonly string $kind;
    public readonly string $id;

    public function __construct(
        ResultMapIr|EmbeddableMapIr|WriteMapIr $map,
        public readonly string $property,
        string $message,
        ?\Throwable $previous = null,
    ) {
        $this->kind = match (true) {
            $map instanceof ResultMapIr => 'resultMap',
            $map instanceof WriteMapIr => 'writeMap',
            default => 'embeddableMap',
        };
        $this->id = $map->getId();
        parent::__construct("{$this->kind} '{$this->id}' property '{$property}': {$message}", previous: $previous);
    }

    public static function input(
        WriteMapIr|EmbeddableMapIr $map,
        string $property,
        StatementIr $statement,
        string $token,
        string $path,
        \Throwable $error,
    ): self {
        return new self(
            $map, $property, "Invalid input '{$token}' ({$path}) for '{$statement->id}': " . $error->getMessage(), $error,
        );
    }
}
