<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/** @internal One linked secondary read, independent of the path used to reach its owner. */
final readonly class RelationQuery
{
    /** The statement supplying rows. A separate batch method supersedes the single-key method. */
    public StatementIr $source;
    /** Rebuilding objects from cached rows still enters this map. A proxy ends the current traversal. */
    public ?string $eagerMapId;
    public string $client;
    public string $property;
    public ?string $cacheId;
    /** @var array<string, 'int'|'string'|'bool'|'float'> Conversions applied to columns before calling the loader. */
    public array $argumentTypes;

    /** @param array<string, string> $columns */
    public function __construct(
        public ResultMapIr $parent,
        public RelationMapIr $relation,
        public StatementIr $select,
        public ?StatementIr $batchSelect,
        public ?ResultMapIr $target,
        public array $columns,
    ) {
        $this->source = $batchSelect ?? $select;
        $this->eagerMapId = $relation->isLazy() ? null : $target?->getId();
        $this->client = $this->source->client;
        $this->property = $relation->getProperty();
        $this->cacheId = $relation->hasCache() ? $relation->relationId($parent->getType()) : null;
        $types = [];
        foreach ($select->signature->parameters ?? [] as $name => $type) {
            if (in_array($type->name, ['int', 'string', 'bool'], true)
                || ($type->name === 'float' && $relation->getKind() === RelationMapIr::KIND_COLLECTION)) {
                $types[$name] = $type->name;
            }
        }
        $this->argumentTypes = $types;
    }

    public static function key(ResultMapIr $parent, RelationMapIr $relation): string
    {
        return $parent->getId() . '.' . $relation->getProperty();
    }
}
