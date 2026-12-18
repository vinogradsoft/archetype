<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/**
 * @internal Immutable indexes for one mapper generation.
 *
 * @phpstan-type ResultMapLookup array{statementId:string, paramOrder:string[], paramColumns:array<string,string>}
 * @phpstan-type RelationConfig array{
 *     relationId:string, usage:string, region:string, client:string, idColumns:string[], ownerType:string, targetType:string,
 *     paramOrder:string[], paramColumns:array<string,string>,
 *     ownerProperties:?array<string,string>, ownerLookup:?ResultMapLookup,
 *     targetProperties:?array<string,string>, targetLookup:?ResultMapLookup
 * }
 * @phpstan-type CrudBinding array{relationId:string, mapId:string}
 * @phpstan-type RelationMutation array{
 *     relationId:string, ownerMapId:string, targetMapId:string, mutationType:string, batchParam:?string,
 *     paramOrder:string[], paramColumns:array<string,string>, ownerProperties:?array<string,string>,
 *     targetProperties:?array<string,string>, targetLookup:?ResultMapLookup
 * }
 */
final readonly class CollectionCachePlan
{
    /**
     * @param array<string, RelationConfig> $relations
     * @param array<string, list<string>> $ownerIdsByType
     * @param array<string, list<string>> $targetIdsByType
     * @param array<string, list<CrudBinding>> $ownerCrudByStatement
     * @param array<string, list<CrudBinding>> $targetCrudByStatement
     * @param array<string, list<RelationMutation>> $mutationsByStatement
     */
    public function __construct(
        public array $relations,
        public array $ownerIdsByType,
        public array $targetIdsByType,
        public array $ownerCrudByStatement,
        public array $targetCrudByStatement,
        public array $mutationsByStatement,
    ) {}

    public function affectsType(string $type): bool
    {
        $type = ltrim($type, '\\');
        return isset($this->ownerIdsByType[$type]) || isset($this->targetIdsByType[$type]);
    }
}
