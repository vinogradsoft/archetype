<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\WriteFieldIr;
use Archetype\Codegen\Ir\WriteMapIr;

/** @internal One read, optionally followed by an embedded field when the first value is not null. */
final readonly class MappedPath
{
    /** $source is the starting map and $field is the terminal field. Raw inputs can lack either. */
    public function __construct(
        public ResultMapIr|EmbeddableMapIr|WriteMapIr|null $source,
        public FieldMapIr|WriteFieldIr|null $field,
        public string $property,
        public PropertyReadKind $kind = PropertyReadKind::Reflection,
        public ?string $method = null,
        public ?self $leaf = null,
    ) {}

    /** A batch item has no declared element type. Only the mapped getter remains a direct call. */
    public function access(bool $typeKnown): PropertyReadKind
    {
        return !$typeKnown && $this->kind === PropertyReadKind::Property ? PropertyReadKind::Reflection : $this->kind;
    }

    public function withLeaf(self $leaf): self
    {
        return new self($this->source, $leaf->field, $this->property, $this->kind, $this->method, $leaf);
    }
}
