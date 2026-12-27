<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\PrimaryKeyLookup;
use Archetype\Codegen\Ir\StatementIr;

/**
 * @internal Immutable indexes for one mapper generation.
 *
 * @phpstan-type RelationConfig array{
 *     relationId:string, usage:string, region:string, client:string, idColumns:string[], ownerType:string, targetType:string,
 *     exactInteger:bool, paramOrder:string[], paramColumns:array<string,string>, paramTypes:array<string,'int'|'string'|'bool'|'float'>,
 *     ownerProperties:?array<string,string>, ownerLookup:?PrimaryKeyLookup,
 *     targetProperties:?array<string,string>, targetLookup:?PrimaryKeyLookup, targetMapId:string, targetSource:string,
 *     targetKeyColumns:?array<string,string>, targetKeyAliases:?array<string,string>
 * }
 * @phpstan-type CrudBinding array{relationId:string, mapId:string}
 * @phpstan-type RelationMutation array{
 *     relationId:string, ownerMapId:string, targetMapId:string, mutationType:string, batchParam:?string,
 *     paramOrder:string[], paramColumns:array<string,string>, ownerProperties:?array<string,string>,
 *     targetProperties:?array<string,string>, targetLookup:?PrimaryKeyLookup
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

    /** @return list<CrudBinding> */
    public function crudFor(string $statementId, CrudSide $side): array
    {
        return $side === CrudSide::OWNER
            ? ($this->ownerCrudByStatement[$statementId] ?? [])
            : ($this->targetCrudByStatement[$statementId] ?? []);
    }

    /**
     * The relation's column attribute names the owner's row. A write to a
     * member needs the corresponding columns on the other side of the join.
     * @param RelationConfig $config
     * @return RelationConfig
     */
    public static function forWrite(array $config, CrudSide $side, StatementIr $statement): array
    {
        if ($side === CrudSide::OWNER) {
            return $config;
        }
        if ($config['targetKeyColumns'] !== null) {
            $config['paramColumns'] = $config['targetKeyColumns'];
        } elseif (array_intersect($config['paramColumns'], $config['idColumns']) !== []) {
            throw StatementPlanException::collectionMutation(
                $statement, $config['relationId'],
                'an owner column that overlaps the member ID. Alias the owner column to the member foreign key',
            );
        }
        return $config;
    }

    public function affectsType(string $type): bool
    {
        $type = ltrim($type, '\\');
        return isset($this->ownerIdsByType[$type]) || isset($this->targetIdsByType[$type]);
    }
}
