<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\RelationQuery;

/** @internal Shared by all paths to an owner. Refer to compiled methods by ID to allow recursive selects. */
abstract readonly class RelationLoad
{
    public string $selectId;
    public string $client;
    public string $kind;
    public ?CollectionPlan $collection;
    public ?string $cacheId;
    public ?int $maxDepth;
    public ?string $depthKey;
    /** @var array<string, string> Owner columns in single-select parameter order, before adding the path prefix. */
    public array $columns;
    /** @var array<string, 'int'|'string'|'bool'> */
    public array $argumentTypes;

    public function __construct(
        RelationQuery $query,
        public ?PropertyAssignment $backref,
    ) {
        $this->selectId = $query->select->id;
        $this->client = $query->client;
        $this->kind = $query->relation->getKind();
        $this->collection = CollectionPlan::forRelation($query->parent, $query->relation);
        $this->cacheId = $query->cacheId;
        $this->maxDepth = $query->relation->getMaxDepth();
        $this->depthKey = $this->maxDepth === null ? null : RelationQuery::key($query->parent, $query->relation);
        $this->columns = $query->columns;
        $types = [];
        foreach ($query->select->signature->parameters ?? [] as $name => $type) {
            if (in_array($type->name, ['int', 'string', 'bool'], true)) {
                $types[$name] = $type->name;
            }
        }
        $this->argumentTypes = $types;
    }
}
