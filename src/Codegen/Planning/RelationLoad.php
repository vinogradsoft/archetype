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
    public ?string $collectionClass;
    public ?string $cacheId;
    /** @var array<string, string> Owner columns in single-select parameter order, before adding the path prefix. */
    public array $columns;
    /** @var array<string, 'int'|'string'> */
    public array $argumentTypes;

    public function __construct(
        RelationQuery $query,
        public ?PropertyAssignment $backref,
    ) {
        $this->selectId = $query->select->id;
        $this->client = $query->client;
        $this->kind = $query->relation->getKind();
        $this->collectionClass = $query->relation->getCollectionClass();
        $this->cacheId = $query->cacheId;
        $this->columns = $query->columns;
        $types = [];
        foreach ($query->select->signature->parameters ?? [] as $name => $type) {
            if ($type->name === 'int' || $type->name === 'string') {
                $types[$name] = $type->name;
            }
        }
        $this->argumentTypes = $types;
    }
}
