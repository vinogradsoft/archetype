<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\CollectionKeyComparison;
use Archetype\Codegen\Analysis\PrimaryKeyLookup;
use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlBoundSelect;

/**
 * @phpstan-import-type RelationConfig from CollectionCachePlan
 * @phpstan-import-type CrudBinding from CollectionCachePlan
 */
final class L2CollectionCachePlanner
{
    public function plan(LinkedMapping $linked): CollectionCachePlan
    {
        $mapper = $linked->mapper;
        $relations = $mutations = [];
        foreach ($linked->queries as $query) {
            if ($query->cacheId === null) {
                continue;
            }
            $ownerMap = $query->parent;
            $relation = $query->relation;
            $config = $this->resolveRelation($linked, $query);
            $relationId = $config['relationId'];
            if (isset($relations[$relationId]) && $relations[$relationId] !== $config) {
                throw new \RuntimeException("Conflicting collection cache config for relation '{$relationId}'.");
            }
            $relations[$relationId] = $config;

            // Distinct maps for one PHP type can share a cache but declare different writes.
            foreach ($this->relationMutationStatements($mapper, $relation) as $mutation) {
                $columns = $mutation['batchParam'] === null
                    ? ($config['targetKeyColumns'] ?? $config['paramColumns'])
                    : CollectionCachePlan::forWrite(
                        $config, CrudSide::TARGET, $linked->statements[$mutation['statementId']]->statement,
                    )['paramColumns'];
                $mutations[$mutation['statementId']][] = [
                    'relationId' => $relationId,
                    'ownerMapId' => $ownerMap->getId(),
                    'targetMapId' => $config['targetMapId'],
                    'mutationType' => $mutation['mutationType'],
                    'batchParam' => $mutation['batchParam'],
                    'paramOrder' => $config['paramOrder'],
                    'paramColumns' => $columns,
                    'ownerProperties' => $config['ownerProperties'],
                    'targetProperties' => $config['targetProperties'],
                    'targetLookup' => $config['targetLookup'],
                ];
            }
        }

        if ($relations === []) {
            return new CollectionCachePlan([], [], [], [], [], []);
        }

        // Each relation ID occurs once. Both indexes inherit its deterministic order.
        ksort($relations);
        $owners = $targets = [];
        foreach ($relations as $relationId => $config) {
            $owners[$config['ownerType']][] = $relationId;
            $targets[$config['targetType']][] = $relationId;
        }
        ksort($owners);
        ksort($targets);

        return new CollectionCachePlan(
            $relations,
            $owners,
            $targets,
            $this->crudByStatement($linked, $owners),
            $this->crudByStatement($linked, $targets),
            $this->orderByStatement($mutations),
        );
    }

    /**
     * @param array<string, list<string>> $idsByType
     * @return array<string, list<CrudBinding>>
     */
    private function crudByStatement(LinkedMapping $linked, array $idsByType): array
    {
        $bindings = [];
        foreach ($linked->resultColumns as $columns) {
            $map = $columns->map;
            $ids = $idsByType[$columns->type] ?? [];
            if ($ids === []) {
                continue;
            }
            foreach ($this->resultMapCrudStatementIds($map) as $statementId) {
                foreach ($ids as $relationId) {
                    $bindings[$statementId][] = ['relationId' => $relationId, 'mapId' => $map->getId()];
                }
            }
        }
        return $this->orderByStatement($bindings);
    }

    /**
     * @template T of array{relationId:string, ...}
     * @param array<string, list<T>> $byStatement
     * @return array<string, list<T>>
     */
    private function orderByStatement(array $byStatement): array
    {
        ksort($byStatement);
        foreach ($byStatement as $statementId => $entries) {
            if (count($entries) > 1) {
                usort($byStatement[$statementId], static fn(array $a, array $b): int => strcmp($a['relationId'], $b['relationId']));
            }
        }

        return $byStatement;
    }

    /** @return RelationConfig */
    private function resolveRelation(LinkedMapping $linked, RelationQuery $query): array
    {
        $ownerMap = $query->parent;
        $relation = $query->relation;
        $targetResultMap = $query->target ?? throw new \LogicException("Missing resultMap for '{$query->select->id}'");
        $columns = $query->columns;
        $paramOrder = array_keys($columns);
        $targetId = $targetResultMap->getId();
        $lookup = $linked->lookups[$targetId] ?? null;
        $select = self::targetSelect($query, $lookup);
        // The proven single-owner predicate can identify a write key even when
        // the batch projection cannot share an entity entry with a lookup.
        $predicate = $query->batchSelect !== null && $relation->exactInteger
            ? CollectionKeyComparison::direct($query->select) : $select;
        if ($lookup !== null && ($lookup->table !== $predicate?->table || $lookup->client !== $query->client)) {
            $predicate = null;
        }
        [$physical, $aliases] = self::targetKeyColumns($query, $lookup, $predicate) ?? [null, null];
        return [
            'client' => $query->client,
            'relationId' => $query->cacheId,
            'usage' => $relation->getCacheUsage() ?? throw new \LogicException('Missing cache usage'),
            'region' => $relation->getCacheRegion() ?? throw new \LogicException('Missing cache region'),
            'idColumns' => $targetResultMap->getIdColumns(),
            'ownerType' => $linked->resultColumns[$ownerMap->getId()]->type,
            'targetType' => $linked->resultColumns[$targetResultMap->getId()]->type,
            'paramOrder' => $paramOrder,
            'paramTypes' => $query->argumentTypes,
            'exactInteger' => $relation->exactInteger && $physical !== null,
            'paramColumns' => $columns,
            'ownerProperties' => $this->resolveRelationKeyProperties($linked, $ownerMap, $columns),
            'ownerLookup' => $linked->lookups[$ownerMap->getId()] ?? null,
            'targetProperties' => $this->resolveRelationKeyProperties($linked, $targetResultMap, $aliases ?? $physical ?? $columns),
            'targetLookup' => $lookup,
            'targetKeyColumns' => $physical,
            'targetKeyAliases' => $aliases,
            'targetMapId' => $targetId,
            'targetSource' => $lookup !== null && self::sameProjection($query, $lookup, $select)
                ? $lookup->statementId : $query->source->id,
        ];
    }

    private static function targetSelect(RelationQuery $query, ?PrimaryKeyLookup $lookup): ?SqlBoundSelect
    {
        $read = $query->select;
        if ($query->batchSelect !== null || $read->isDynamic() || $read->textSubstitution !== null
            || ($lookup !== null && $read->client !== $lookup->client) || SqlPolicyPlan::needed($read)) {
            return null;
        }
        $sql = $read->sql;
        $order = stripos($sql, 'order') === false ? null : SqlBoundaries::clausePositions($sql)['order'];
        $select = SqlBoundSelect::parse($order === null ? $sql : substr($sql, 0, $order), allowOtherFilters: true);
        return $lookup !== null && $select?->table !== $lookup->table ? null : $select;
    }

    /** Only share a lookup row when every mapped alias comes from the same physical column. */
    private static function sameProjection(RelationQuery $query, PrimaryKeyLookup $lookup, ?SqlBoundSelect $select): bool
    {
        if ($select === null || $query->source->profile !== $lookup->profile) {
            return false;
        }
        foreach ($lookup->required as $name) {
            $column = $select->columns === null ? $name : ($select->columns[$name] ?? null);
            $expected = $lookup->columns === null ? $name : ($lookup->columns[$name] ?? null);
            if ($column === null || $column !== $expected) {
                return false;
            }
        }
        return true;
    }

    /**
     * The owner's id and the member's id may share a name. The loader predicate
     * identifies which member column holds each part of the owner's key.
     * @return array{array<string,string>, ?array<string,string>}|null Physical columns for DML and
     *         aliases for hydration, both keyed by loader parameter in cache key order.
     */
    private static function targetKeyColumns(RelationQuery $query, ?PrimaryKeyLookup $lookup, ?SqlBoundSelect $select): ?array
    {
        if ($select === null || count($select->predicates) !== count($query->columns)) {
            return null;
        }
        $columns = array_flip($select->predicates);
        if (array_diff_key($query->columns, $columns) !== []) {
            return null;
        }
        $physical = array_replace($query->columns, $columns);
        $projection = $lookup === null ? array_flip($select->columns ?? []) : [];
        $aliases = [];
        foreach ($physical as $param => $column) {
            $alias = $lookup === null ? ($projection[$column] ?? $column) : $lookup->outputFor($column, null);
            if ($alias === null) {
                return [$physical, null];
            }
            $aliases[$param] = $alias;
        }
        return [$physical, $aliases];
    }

    /**
     * @param array<string, string> $columns
     * @return array<string, string>|null
     */
    private function resolveRelationKeyProperties(LinkedMapping $linked, ResultMapIr $resultMap, array $columns): ?array
    {
        // Resolve conflicts among writes before comparing physical columns with independent read aliases.
        $writes = CollectionKeyColumnCandidates::forWrites($linked, $resultMap, $this->resultMapCrudStatementIds($resultMap));
        $columnProperties = CollectionKeyColumnCandidates::combine($linked->resultColumns[$resultMap->getId()]->properties, $writes);
        $properties = [];
        foreach ($columns as $paramName => $column) {
            $property = $this->resolveRelationParamProperty($resultMap, $columnProperties, $paramName, $column);
            if (!is_string($property) || $property === '') {
                return null;
            }

            $properties[$paramName] = $property;
        }

        return $properties;
    }

    /**
     * @param array<string, string> $columnProperties
     */
    private function resolveRelationParamProperty(
        ResultMapIr $resultMap,
        array $columnProperties,
        string $paramName,
        string $column
    ): ?string {
        $direct = $columnProperties[$column] ?? null;
        if (is_string($direct) && $direct !== '') {
            return $direct;
        }

        $typePrefixCamel = lcfirst(GeneratedNames::shortClass($resultMap->getType()));
        $typePrefixSnake = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', GeneratedNames::shortClass($resultMap->getType())) ?? '');

        $tokens = [$column, $paramName];
        foreach ([[$column, $typePrefixSnake], [$paramName, $typePrefixCamel]] as [$token, $prefix]) {
            if ($prefix === '') {
                continue;
            }
            if (str_starts_with($token, $prefix . '_')) {
                $tokens[] = substr($token, strlen($prefix) + 1);
            }
            if (str_starts_with($token, $prefix) && strlen($token) > strlen($prefix)) {
                $tail = substr($token, strlen($prefix));
                $tokens[] = lcfirst($tail);
            }
        }

        foreach ($tokens as $token) {
            if ($token === '') {
                continue;
            }
            $property = WriteMapPropertyMatcher::propertyForToken($columnProperties, $token);
            if (is_string($property) && $property !== '') {
                return $property;
            }
        }

        return null;
    }

    /**
     * @return list<array{statementId:string, mutationType:string, batchParam:?string}>
     */
    private function relationMutationStatements(MapperIr $mapper, RelationMapIr $relation): array
    {
        $statements = [
            ['statementId' => $relation->getLinkId(), 'mutationType' => 'link', 'batchParam' => null],
            ['statementId' => $relation->getUnlinkId(), 'mutationType' => 'unlink', 'batchParam' => null],
            ['statementId' => $relation->getUnlinkByOwnerId(), 'mutationType' => 'unlink_by_owner', 'batchParam' => null],
            ['statementId' => $relation->getOrphanRemovalByOwnerId(), 'mutationType' => 'orphan_removal_by_owner', 'batchParam' => null],
            ['statementId' => $relation->getDetachId(), 'mutationType' => 'detach', 'batchParam' => null],
            [
                'statementId' => $relation->getInsertBatchId(),
                'mutationType' => 'insert_batch',
                'batchParam' => $this->resolveRelationBatchParamName(
                    $mapper,
                    $relation->getInsertBatchId(),
                    $relation->getInsertBatchParam()
                ),
            ],
            [
                'statementId' => $relation->getUpdateBatchId(),
                'mutationType' => 'update_batch',
                'batchParam' => $this->resolveRelationBatchParamName(
                    $mapper,
                    $relation->getUpdateBatchId(),
                    $relation->getUpdateBatchParam()
                ),
            ],
            [
                'statementId' => $relation->getDetachBatchId(),
                'mutationType' => 'detach_batch',
                'batchParam' => $this->resolveRelationBatchParamName(
                    $mapper,
                    $relation->getDetachBatchId(),
                    $relation->getDetachBatchParam()
                ),
            ],
            [
                'statementId' => $relation->getDeleteBatchId(),
                'mutationType' => 'delete_batch',
                'batchParam' => $this->resolveRelationBatchParamName(
                    $mapper,
                    $relation->getDeleteBatchId(),
                    $relation->getDeleteBatchParam()
                ),
            ],
        ];

        $result = [];
        $seen = [];
        foreach ($statements as $statement) {
            $statementId = $statement['statementId'];
            if ($statementId === null || $statementId === '' || isset($seen[$statementId])) {
                continue;
            }

            $seen[$statementId] = true;
            $result[] = [
                'statementId' => $statementId,
                'mutationType' => $statement['mutationType'],
                'batchParam' => $statement['batchParam'],
            ];
        }

        return $result;
    }

    private function resolveRelationBatchParamName(
        MapperIr $mapper,
        ?string $statementId,
        ?string $explicitParam
    ): ?string {
        if ($statementId === null || $statementId === '') {
            return null;
        }
        if (is_string($explicitParam) && $explicitParam !== '') {
            return $explicitParam;
        }

        $statement = $mapper->getStatement($statementId);
        if ($statement === null) {
            throw new \RuntimeException("Unknown statement '{$statementId}' for relation batch cache plan.");
        }

        $orderedParams = $statement->getParamOrder();
        if (count($orderedParams) !== 1) {
            return null;
        }

        return $orderedParams[0];
    }

    /**
     * @return string[]
     */
    private function resultMapCrudStatementIds(ResultMapIr $resultMap): array
    {
        $ids = array_merge($resultMap->getInsertIds(), $resultMap->getUpdateIds(), $resultMap->getDeleteIds());
        $result = [];
        foreach ($ids as $id) {
            if ($id === '' || in_array($id, $result, true)) {
                continue;
            }
            $result[] = $id;
        }

        return $result;
    }
}
