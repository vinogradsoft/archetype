<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\Planner\CrudEvictionPlan;
use Archetype\Codegen\Generator\Planner\GraphWriteStep;
use Archetype\Codegen\Generator\Planner\ParameterBinding;
use Archetype\Codegen\Generator\Planner\ParameterBindingPlan;
use Archetype\Codegen\Generator\Planner\RelationNode;
use Archetype\Codegen\Generator\Planner\StatementReadPlan;
use Archetype\Codegen\Ir\StatementIr;

/** @internal Project one selected plan into plain data without invoking renderers, clients or user methods. */
final class StatementExplanation
{
    /** @return array<string,mixed> */
    public static function describe(CompiledMapping $mapping, StatementIr $statement): array
    {
        $id = $statement->getId();
        $plan = $mapping->sql[$id];
        $read = $mapping->reads->statements[$id] ?? null;
        $report = [
            'mapper' => $mapping->mapper->getNamespace(),
            'interface' => $mapping->mapper->getInterface()?->name,
            'statement' => $id,
            'kind' => $statement->getKind(),
            'client' => $statement->getClient(),
            'dialect' => $mapping->dialect->value ?? 'auto',
            'profile' => $statement->getProfile(),
            'parameters' => $statement->getParamOrder(),
            'inputs' => self::inputs($mapping->bindings[$id]),
            'returnType' => $statement->getReturnType(),
            'textSubstitution' => $statement->getTextSubstitution(),
            'variants' => StatementSql::variants($plan, $mapping->dialect, $id, StatementSql::runtimeShape($statement)),
            'policies' => self::present([
                'tenantColumn' => $statement->getTenantColumn(),
                'tenantParam' => $statement->getTenantParam(),
                'globalFilters' => $statement->getGlobalFilters(),
                'softDeleteColumn' => $statement->getSoftDeleteColumn(),
                'withDeletedParam' => $statement->getWithDeletedParam(),
                'policyScopeParam' => $statement->getPolicyScopeParam(),
                'insertValues' => $statement->getInsertPolicyValues(),
                'auditAssignments' => $statement->getAuditUpdateAssignments(),
            ]),
        ];
        if ($statement->isDynamic()) {
            $report['parameterAliases'] = array_filter(
                $plan->keys,
                static fn(string $key, string $path): bool => $key !== $path,
                ARRAY_FILTER_USE_BOTH
            );
        }
        if ($read !== null) {
            $report['read'] = self::read($statement, $read);
        } else {
            $report['write'] = self::write($mapping, $statement);
        }
        $selectKey = $statement->getSelectKey();
        if ($selectKey !== null) {
            $report['selectKey'] = self::present([
                'order' => $selectKey->getOrder(),
                'property' => $selectKey->getKeyProperty(),
                'parameter' => $selectKey->getKeyParam(),
                'fromParam' => $selectKey->getKeyFromParam(),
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
    private static function read(StatementIr $statement, StatementReadPlan $read): array
    {
        $map = $read->map;
        return self::present([
            'resultMap' => $map?->getId(),
            'type' => $map?->getType() ?? $statement->getSelectResultType(),
            'idColumns' => $map?->getIdColumns(),
            'tracksIdentity' => $read->tracksIdentity,
            'primaryKeyLookup' => $read->lookup,
            'stream' => $read->stream,
            'cursor' => $read->cursor,
            'sharedRows' => $read->shareRows,
            'lock' => $statement->getLockMode(),
            'lockWait' => $statement->getLockWait(),
            'modifiers' => $read->modifiers,
            'pageWithCriteria' => $read->pageWithCriteria,
            'relations' => $read->relations === null ? [] : self::relations($read->relations->root),
            'entityCache' => $map?->hasCache() ? ['usage' => $map->getCacheUsage(), 'region' => $map->getCacheRegion()] : null,
            'queryCache' => $statement->getResultCacheTtl() === null ? null : [
                'mode' => $statement->getResultCacheMode(),
                'ttl' => $statement->getResultCacheTtl(),
                'region' => $statement->getResultCacheRegion(),
            ],
        ]);
    }

    /** @return list<array<string,mixed>> */
    private static function relations(RelationNode $node, string $path = ''): array
    {
        $relations = [];
        foreach ($node->children as $child) {
            $property = $path . $child->property;
            $relations[] = [
                'path' => $property, 'kind' => $child->kind, 'load' => 'join',
                'resultMap' => $child->resultMap->getId(), 'prefix' => $child->prefix,
            ];
            array_push($relations, ...self::relations($child, $property . '.'));
        }
        foreach ($node->selectRelations as $source) {
            $relation = $source->query;
            $relations[] = self::present([
                'path' => $path . $relation->property,
                'kind' => $relation->kind,
                'load' => $source->lazy !== null ? 'lazy' : ($relation->batchSelect === null ? 'select' : 'batch'),
                'proxy' => $source->lazy?->proxyClass,
                'loader' => $source->lazy?->loaderMethod,
                'reload' => $source->lazy?->reset?->name,
                'select' => $relation->select->getId(),
                'batchSelect' => $relation->batchSelect?->getId(),
                'batchChunk' => $relation->batchChunk,
                'client' => ($relation->batchSelect ?? $relation->select)->getClient(),
                'columns' => $relation->columns,
                'collectionCache' => $relation->cacheId,
            ]);
        }
        return $relations;
    }

    /** @return array<string,mixed> */
    private static function write(CompiledMapping $mapping, StatementIr $statement): array
    {
        $id = $statement->getId();
        $direct = $mapping->writes->direct;
        $evictions = [];
        foreach (['owner' => $direct->owners, 'relation' => $direct->relations, 'target' => $direct->targets] as $side => $plans) {
            foreach ($plans[$id] ?? [] as $plan) {
                $path = $plan instanceof CrudEvictionPlan ? $plan->emission->path : $plan->path;
                $evictions[] = self::present([
                    'relation' => $plan->relationId, 'side' => $side, 'path' => $path->value,
                    'key' => $plan->order, 'lookup' => $plan->lookup?->statementId,
                ]);
            }
        }
        $graph = [];
        if ($mapping->writeGraph->enabled) {
            foreach ($mapping->writes->operations as $map => $operations) {
                foreach (['insert' => $operations->insert, 'update' => $operations->update, 'delete' => $operations->delete] as $kind => $operation) {
                    if ($operation === null || !array_any($operation->steps, static fn(GraphWriteStep $step) => $step->statement === $statement)) {
                        continue;
                    }
                    $graph[] = [
                        'resultMap' => $map, 'operation' => $kind, 'transactionClient' => $operation->client,
                        'order' => array_map(static fn(GraphWriteStep $step) => $step->statement->getId(), $operation->steps),
                        'snapshot' => $operation->snapshot->name,
                    ];
                }
            }
        }
        $regions = $mapping->mapper->queryCacheRegions();
        return self::present([
            'writeMap' => $statement->getWriteMapId(),
            'writeParam' => $statement->getWriteParam(),
            'bulkParam' => $statement->getBulkParam(),
            'upsert' => $statement->getUpsertDialect(),
            'returning' => $statement->getReturning(),
            'lastInsertId' => $statement->requiresLastInsertId(),
            'optimisticLock' => $statement->isOptimisticLock(),
            'versionProperty' => $statement->getVersionProperty(),
            'invalidateQueries' => $statement->isResultCacheEvictEnabled() && $regions !== []
                ? ($statement->getResultCacheEvictRegions() ?: $regions) : null,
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
