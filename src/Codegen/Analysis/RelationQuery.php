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
    public ?string $cacheId;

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
        $this->property = $relation->getProperty();
        $this->cacheId = $relation->hasCache() ? $relation->relationId($parent->getType()) : null;
    }

    public static function key(ResultMapIr $parent, RelationMapIr $relation): string
    {
        return $parent->getId() . '.' . $relation->getProperty();
    }
}
