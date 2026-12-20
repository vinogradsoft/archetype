<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/** @internal One linked secondary read, independent of the path used to reach its owner. */
final readonly class RelationQuery
{
    public string $client;
    public string $property;
    public string $kind;
    public ?string $collectionClass;
    public ?int $batchChunk;
    public ?string $cacheId;
    /** @var array<string, 'int'|'string'> */
    public array $argumentTypes;
    public bool $composite;

    /** @param array<string, string> $columns */
    public function __construct(
        public ResultMapIr $parent,
        public RelationMapIr $relation,
        public StatementIr $select,
        public ?StatementIr $batchSelect,
        public ?ResultMapIr $target,
        public array $columns,
    ) {
        $this->client = ($batchSelect ?? $select)->client;
        $this->kind = $relation->getKind();
        $this->property = $relation->getProperty();
        $this->collectionClass = $relation->getCollectionClass();
        $this->batchChunk = $relation->getBatchChunk();
        $this->cacheId = $relation->hasCache() ? $relation->relationId($parent->getType()) : null;
        $this->composite = count($columns) > 1;
        $types = [];
        foreach ($select->signature->parameters ?? [] as $name => $type) {
            if ($type->name === 'int' || $type->name === 'string') {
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
