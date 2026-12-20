<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/** @internal One linked secondary read, independent of the path used to reach its owner. */
final readonly class RelationQuery
{
    public string $selectId;
    public ?string $batchSelectId;
    public string $client;
    public string $property;
    public string $kind;
    public ?string $collectionClass;
    public ?string $backref;
    public ?int $batchChunk;
    public ?string $cacheId;
    public ?string $parentAssignAccess;
    public ?string $backrefAssignAccess;
    /** @var array<string, 'int'|'string'> */
    public array $argumentTypes;
    public bool $composite;

    /** @param array<string, string> $columns */
    public function __construct(
        MapperIr $mapper,
        public ResultMapIr $parent,
        public RelationMapIr $relation,
        StatementIr $select,
        ?StatementIr $batchSelect,
        public ?ResultMapIr $target,
        public array $columns,
    ) {
        $this->selectId = $select->getId();
        $this->batchSelectId = $batchSelect?->getId();
        $this->client = ($batchSelect ?? $select)->getClient();
        $this->kind = $relation->getKind();
        $this->property = $relation->getProperty();
        $this->collectionClass = $relation->getCollectionClass();
        $this->backref = $relation->getBackref();
        $this->batchChunk = $relation->getBatchChunk();
        $this->cacheId = $relation->hasCache() ? $relation->relationId($parent->getType()) : null;
        $this->parentAssignAccess = self::assignAccess($mapper, $parent);
        $this->backrefAssignAccess = $this->backref === null ? null : self::assignAccess($mapper, $target);
        $this->composite = count($columns) > 1;
        $types = [];
        foreach ($select->getMethodSignature()->parameters ?? [] as $name => $type) {
            if ($type->name === 'int' || $type->name === 'string') {
                $types[$name] = $type->name;
            }
        }
        $this->argumentTypes = $types;
    }

    public static function assignAccess(MapperIr $mapper, ?ResultMapIr $map): ?string
    {
        $access = $map?->getAssignAccess() ?? $mapper->getAssignAccess();
        return $access === 'mixed' ? null : $access;
    }

    public static function key(ResultMapIr $parent, RelationMapIr $relation): string
    {
        return $parent->getId() . '.' . $relation->getProperty();
    }
}
