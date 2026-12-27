<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Planning\BatchSelectPlan;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Planning\CompiledSelect;
use Archetype\Codegen\Planning\DmlResult;
use Archetype\Codegen\Planning\GraphWriteStep;
use Archetype\Codegen\Planning\LazyRelationPlan;
use Archetype\Codegen\Planning\ParameterBinding;
use Archetype\Codegen\Planning\ParameterBindingPlan;
use Archetype\Codegen\Planning\RelationNode;

/** @internal Project one selected plan into plain data without invoking renderers, clients or user methods. */
final class StatementExplanation
{
    /** @return array<string,mixed> */
    public static function describe(CompiledMapping $mapping, string $id): array
    {
        $statement = $mapping->statement($id);
        $plan = $statement->sql;
        $read = $statement instanceof CompiledSelect ? $statement->options : null;
        $write = $statement instanceof CompiledDml ? $statement : null;
        $report = [
            'mapper' => $mapping->mapper->getNamespace(),
            'interface' => $mapping->mapper->getInterface()?->name,
            'statement' => $id,
            'kind' => $statement->kind,
            'client' => $statement->client,
            'dialect' => $mapping->dialect->value ?? 'auto',
            'profile' => $statement->profile,
            'parameters' => $statement->parameterOrder,
            'inputs' => self::inputs($statement->bindings),
            'returnType' => $statement->returnType,
            'allowsNull' => $statement->allowsNull,
            'result' => $statement->result->value,
            'textSubstitution' => $statement->textSubstitution,
            'variants' => StatementSql::variants($plan, $mapping->dialect, $id, StatementSql::runtimeShape($statement)),
            'policies' => self::present([
                'tenantColumn' => $statement->tenantColumn,
                'tenantParam' => $statement->tenantParam,
                'globalFilters' => $read?->globalFilters,
                'softDeleteColumn' => $read?->softDeleteColumn,
                'withDeletedParam' => $read?->withDeletedParam,
                'policyScopeParam' => $read?->policyScopeParam,
                'insertValues' => $write?->insertValues,
                'auditAssignments' => $write?->auditAssignments,
            ]),
        ];
        if ($plan->primary->nodes !== null) {
            $report['parameterAliases'] = array_filter(
                $plan->keys,
                static fn(string $key, string $path): bool => $key !== $path,
                ARRAY_FILTER_USE_BOTH
            );
        }
        if ($statement instanceof CompiledSelect) {
            $report['read'] = self::read($statement);
        } else {
            $report['write'] = self::write($mapping, $statement);
        }
        $selectKey = $write?->insert?->selectKey;
        if ($selectKey !== null) {
            $report['selectKey'] = self::present([
                'order' => $selectKey->order,
                'property' => $selectKey->keyProperty,
                'parameter' => $selectKey->keyParam,
                'fromParam' => $selectKey->keyFromParam,
                'dialects' => $selectKey->dialects,
                'policies' => $selectKey->scope === null ? null : self::present([
                    'tenantColumn' => $statement->tenantColumn,
                    'tenantParam' => $statement->tenantParam,
                    'globalFilters' => $selectKey->scope->globalFilters,
                    'softDeleteColumn' => $selectKey->scope->softDeleteColumn,
                ]),
                'variants' => $plan->selectKey === null ? null
                    : StatementSql::variants($plan->selectKey, $mapping->dialect, $id, null),
            ]);
        }
        return $report;
    }

    /** @return list<array<string, mixed>> */
    private static function inputs(ParameterBindingPlan $plan): array
    {
        $result = [];
        foreach ([0 => $plan->inputs] + $plan->locals as $scope => $inputs) {
            foreach ($inputs as $binding) {
                $result[] = self::input($binding, $scope);
            }
        }
        return $result;
    }

    /** @return array<string, mixed> */
    private static function input(ParameterBinding $binding, int $scope): array
    {
        $read = $binding->read;
        return self::present([
            'path' => $binding->path,
            'source' => $binding->source->value,
            'scope' => $scope === 0 ? null : $scope,
            'root' => $binding->root,
            'type' => $binding->type?->name,
            'nullable' => $binding->type?->allowsNull,
            'property' => $binding->property(),
            'access' => $read?->kind->value,
            'method' => $read?->method,
            'propertyMap' => $read?->mapId,
            'converter' => $read?->field?->getConverter(),
            'cast' => $read?->field?->getCast(),
            'embeddedAccess' => $binding->embedded?->kind->value,
            'embeddedMethod' => $binding->embedded?->method,
        ]);
    }

    /** @return array<string,mixed> */
    private static function read(CompiledSelect $read): array
    {
        $map = $read->map;
        return self::present([
            'resultMap' => $map?->getId(),
            'type' => $map?->getType() ?? $read->options->resultType,
            'idColumns' => $map?->getIdColumns(),
            'tracksIdentity' => $read->tracksIdentity,
            'primaryKeyLookup' => $read->reuseIdentity ? $read->lookup->bindings : null,
            'cacheLookup' => $read->lookup === null ? null : [
                'table' => $read->lookup->table, 'columns' => $read->lookup->columns ?? '*',
                'arguments' => $read->lookup->arguments,
            ],
            'stream' => $read->options->stream,
            'cursor' => $read->cursor,
            'sharedRows' => $read->shareRows,
            'lock' => $read->options->lockMode,
            'lockWait' => $read->options->lockWait,
            'modifiers' => $read->bindings->modifiers,
            'pageWithCriteria' => $read->pageWithCriteria,
            'relations' => $read->relations === null ? [] : self::relations($read->relations->root),
            'entityCache' => $map?->hasCache() ? ['usage' => $map->getCacheUsage(), 'region' => $map->getCacheRegion()] : null,
            'queryCache' => $read->queryCache === null ? null : [
                'mode' => $read->queryCache->mode,
                'ttl' => $read->queryCache->ttl,
                'region' => $read->queryCache->region,
            ],
        ]);
    }

    /** @return list<array<string,mixed>> */
    private static function relations(RelationNode $node, string $path = ''): array
    {
        $relations = [];
        foreach ($node->children as $child) {
            $property = $path . $child->assignment->property;
            $relations[] = [
                'path' => $property, 'kind' => $child->kind, 'load' => 'join',
                'resultMap' => $child->resultMap->getId(), 'prefix' => $child->prefix,
            ];
            array_push($relations, ...self::relations($child, $property . '.'));
        }
        foreach ($node->selectRelations as $source) {
            $relation = $source->load;
            $lazy = $relation instanceof LazyRelationPlan ? $relation : null;
            $batch = $relation instanceof BatchSelectPlan ? $relation : null;
            $relations[] = self::present([
                'path' => $path . $source->assignment->property,
                'kind' => $relation->kind,
                'load' => $relation::MODE,
                'proxy' => $lazy?->proxyClass,
                'loader' => $lazy?->loaderMethod,
                'reload' => $lazy?->reset?->name,
                'select' => $relation->selectId,
                'batchSelect' => $batch?->batchSelectId,
                'batchChunk' => $batch?->batchChunk,
                'batchPositionColumn' => $batch?->positionColumn,
                'keyComparison' => $relation->exactInteger ? 'exactInteger' : null,
                'maxDepth' => $relation->maxDepth,
                'client' => $relation->client,
                'columns' => $relation->columns,
                'collectionCache' => $relation->cacheId,
            ]);
        }
        return $relations;
    }

    /** @return array<string,mixed> */
    private static function write(CompiledMapping $mapping, CompiledDml $statement): array
    {
        $id = $statement->id;
        $direct = $statement->direct;
        $upsert = $statement->insert?->upsert;
        $entities = [];
        foreach ($direct->entityKeys as $type => $keys) {
            $entities[] = self::present(['type' => $type, 'scope' => $keys === null ? 'type' : 'key', 'bindings' => $keys]);
        }
        $evictions = [];
        foreach ($direct->collectionKeys as $relation => $keys) {
            $evictions[] = self::present([
                'relation' => $relation, 'path' => $keys === null ? 'upsert_region' : 'upsert_key',
                'bindings' => $keys,
            ]);
        }
        foreach (['owner' => $direct->owners, 'relation' => $direct->relations, 'target' => $direct->targets] as $side => $plans) {
            foreach ($plans as $plan) {
                $evictions[] = self::present([
                    'relation' => $plan->relationId, 'side' => $side, 'path' => $plan->path->value,
                    'key' => $plan->order, 'lookup' => $plan->lookup?->source->statementId,
                    'lookupClient' => $plan->lookup?->source->client, 'oldKeyColumns' => $plan->lookup?->rowColumns,
                ]);
            }
        }
        $graph = [];
        if ($mapping->writes->graph->enabled) {
            foreach ($mapping->writes->operations as $map => $operations) {
                foreach (['insert' => $operations->insert, 'update' => $operations->update, 'delete' => $operations->delete] as $kind => $operation) {
                    if ($operation === null || !array_any($operation->steps, static fn(GraphWriteStep $step) => $step->statementId === $id)) {
                        continue;
                    }
                    $graph[] = [
                        'resultMap' => $map, 'operation' => $kind, 'transactionClient' => $operation->client,
                        'order' => array_map(static fn(GraphWriteStep $step) => $step->statementId, $operation->steps),
                        'snapshot' => $operation->snapshot->name,
                    ];
                }
            }
        }
        $regions = $mapping->cache->queryRegions;
        $update = $statement->singleRow;
        return self::present([
            'writeMap' => $statement->writeMap,
            'writeParam' => $statement->writeParam,
            'singleRowUpdate' => $update === null ? null : [
                'resultMap' => $update->map->getId(),
                'argument' => $update->argument,
                'keyBindings' => $update->keyBindings,
                'fields' => $update->fields,
                'masked' => $update->masked,
            ],
            'bulkParam' => $statement->bulkParam,
            'upsert' => $upsert?->dialect,
            'upsertConflict' => $upsert?->conflictColumns,
            'upsertUpdate' => $upsert?->updateColumns,
            'explicitConflictTarget' => $upsert?->explicitTarget,
            'writesOnConflict' => $upsert?->writesOnConflict,
            'returning' => $statement->insert?->returning,
            'lastInsertId' => $statement->result === DmlResult::LastInsertId,
            'optimisticLock' => $statement->optimisticLock,
            'versionProperty' => $statement->versionProperty,
            'invalidateQueries' => $statement->invalidateQueries === [] ? $regions : $statement->invalidateQueries,
            'entityEvictions' => $entities,
            'collectionEvictions' => $evictions,
            'writeGraph' => $graph,
        ]);
    }

    /**
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private static function present(array $values): array
    {
        return array_filter($values, static fn(mixed $value): bool => $value !== null && $value !== []);
    }
}
