<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Planning\BatchEvictionPlan;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Planning\CrudEvictionPlan;
use Archetype\Codegen\Planning\CrudSide;
use Archetype\Codegen\Planning\GraphArgument;
use Archetype\Codegen\Planning\CurrentKeyPlan;
use Archetype\Codegen\Planning\KeySourceKind;
use Archetype\Codegen\Planning\LookupOldKeyPlan;
use Archetype\Codegen\Planning\RelationMutationEmissionPath;
use Archetype\Codegen\Planning\SnapshotAction;
use Archetype\Codegen\Planning\StatementKeyPlan;
use Archetype\Codegen\Planning\WriteOperationPlan;

/**
 * @phpstan-import-type ResolvedKey from L2CacheSyncRenderer
 */
final readonly class CollectionMutationRenderer
{
    private MappedPathRenderer $paths;

    public function __construct(
        private GeneratorContext $context,
        MappedStateRenderer $access,
        private L2CacheSyncRenderer $l2CacheSyncRenderer,
        private MethodScope $scope,
    ) {
        $this->paths = new MappedPathRenderer($access, $scope);
    }

    /**
     * @return array{string[], string[], array<string, string>} Setup, cache actions and batch inputs to forward.
     */
    public function renderDirect(CompiledDml $statement): array
    {
        $reads = [];
        [$ownerSetup, $ownerAction, $ownerCaptureVars, $ownerChanges] = $this->renderCrud(
            $statement->direct->owners, $reads, '$fields', $statement,
        );
        [$relationSetup, $relationAction, $relationCaptureVars, $snapshots] = $this->renderRelations($statement);
        [$targetSetup, $targetAction, $targetCaptureVars, $targetChanges] = $this->renderCrud(
            $statement->direct->targets, $reads, '$fields', $statement,
        );

        $setup = array_merge($reads, $ownerSetup, $relationSetup, $targetSetup);
        $action = array_merge($ownerAction, $relationAction, $targetAction);
        $captureVars = array_merge($ownerCaptureVars, $relationCaptureVars, $targetCaptureVars);

        if ($action === []) {
            return [[], [], []];
        }

        $immediate = [...$ownerChanges, ...$targetChanges];
        $captures = array_values(array_unique($captureVars));

        return [
            $setup,
            $this->l2CacheSyncRenderer->renderSyncAction(
                $immediate, $action, $captures, $statement->client, $this->scope->local('__cacheTx'),
            ),
            $snapshots,
        ];
    }

    /** @return array{string[], string[]} */
    public function renderGraph(ResultMapIr $map, WriteOperationPlan $operation, ?string $fields): array
    {
        $reads = [];
        if ($operation->readsCollectionSnapshot) {
            $type = $this->context->identityTypeLiteral($map);
            $reads[] = "\$__collectionSnapshot = \$this->snapshotStore->get({$type}, \$__key);";
        }
        [$setup, $action, $captures] = $this->renderCrud($operation->evictions, $reads, $fields);

        return [
            [...$reads, ...$setup],
            $this->l2CacheSyncRenderer->renderSyncAction(
                [], $action, $captures, $operation->client, $this->scope->local('__cacheTx'),
            ),
        ];
    }

    /**
     * @param list<CrudEvictionPlan> $plans
     * @param string[] $reads All previous owners must be known before capturing current values.
     * @return array{string[], string[], string[], string[]} Before SQL, after commit, captures and local snapshot changes.
     */
    private function renderCrud(array $plans, array &$reads, ?string $fields, ?CompiledDml $statement = null): array
    {
        $setup = $action = $captureVars = $changes = [];
        foreach ($plans as $index => $plan) {
            $counter = $index + 1;
            $map = $plan->map;
            $prefix = $plan->side === CrudSide::TARGET ? '__colCacheTarget' : '__colCacheOwner';
            $current = $plan->current === null ? null : $this->renderKeyArguments(
                $plan->current, $map, $prefix . 'Arg', $counter,
            );

            $effect = $statement?->collectionSnapshot($plan) ?? SnapshotAction::NONE;
            [$snapshot, $remove] = $this->prepareSnapshot($plan, $statement, $counter, $reads);
            $previous = $plan->snapshotFields === null ? null : $this->l2CacheSyncRenderer->renderSnapshotKey(
                $this->scope, $plan->snapshotFields, $snapshot, $prefix . 'OldArg', $counter,
            );
            $recovery = $plan->recovery === null ? null : $this->renderKeyArguments(
                $plan->recovery, $map, $prefix . ($plan->lookup === null ? 'WhereArg' : 'LookupOldArg'), $counter,
            );
            [$prepare, $evict, $captures] = $this->l2CacheSyncRenderer->renderKeyEviction(
                $this->scope, $plan, $counter, $current, $reads, $previous, $recovery, $fields,
            );
            array_push($setup, ...$prepare);
            array_push($action, ...$evict);
            array_push($captureVars, ...$captures);

            if ($effect === SnapshotAction::NONE || $remove === null) {
                continue;
            }
            if ($effect === SnapshotAction::REMOVE) {
                $changes[] = $remove;
            } elseif ($effect === SnapshotAction::REMOVE_IF_KEY_CHANGED) {
                [$currentKey, $oldKey] = $captures;
                $changes[] = "if ({$snapshot} !== null && {$oldKey} !== {$currentKey}) {";
                $changes[] = '    ' . $remove;
                $changes[] = '}';
            }
        }
        return [$setup, $action, $captureVars, $changes];
    }

    /**
     * Reuse the identity and snapshot of a graph operation or a confirmed single-row update.
     * Other direct writes own the lifetime of the snapshot used for collection invalidation.
     * @param string[] $reads
     * @return array{string, ?string} Snapshot expression and optional removal statement.
     */
    private function prepareSnapshot(CrudEvictionPlan $plan, ?CompiledDml $statement, int $counter, array &$reads): array
    {
        if ($statement === null) {
            return ['$__collectionSnapshot', null];
        }
        if ($plan->identity === null) {
            return ['null', null];
        }
        $map = $plan->map;
        if ($statement->singleRow?->map === $map) {
            return [$this->scope->local('__original'), null];
        }

        [$parts, $values] = $this->renderKeyArguments($plan->identity, $map, '__targetKeyPart', $counter);
        array_push($reads, ...$parts);
        $key = $this->scope->fresh('__targetKey' . $counter);
        $type = $this->context->identityTypeLiteral($map);
        $reads[] = "{$key} = " . $this->context->renderKeyExpr(array_values($values)) . ';';
        $snapshot = 'null';
        if ($plan->snapshotFields !== null) {
            $snapshot = $this->scope->fresh('__targetSnapshot' . $counter);
            $reads[] = "{$snapshot} = {$key} !== null ? \$this->snapshotStore->get({$type}, {$key}) : null;";
        }
        return [$snapshot, "\$this->snapshotStore->remove({$type}, {$key}, {$this->scope->local('__cacheTx')});"];
    }

    /**
     * @return array{string[], string[], string[], array<string, string>}
     */
    private function renderRelations(CompiledDml $statement): array
    {
        $plans = $statement->direct->relations;
        $setup = $action = $captureVars = [];
        $snapshots = [];
        foreach ($plans as $index => $plan) {
            $counter = $index + 1;
            if ($plan instanceof BatchEvictionPlan) {
                $name = $plan->batchParam;
                if (!isset($snapshots[$name])) {
                    // A one-shot input must be read once for both cache keys and the SQL call.
                    $snapshots[$name] = $this->scope->fresh('__colCacheBatchItems' . $counter);
                    array_push($setup, ...$this->renderIterableParamSnapshotSetup($name, $snapshots[$name], $counter));
                }
                [$prepare, $evict, $captures] = $this->renderBatchRelationMutationCollectionCacheAction(
                    $plan, $snapshots[$name], $counter,
                );
            } else {
                $prefix = match ($plan->path) {
                    RelationMutationEmissionPath::OWNER_CURRENT => '__colCacheArg',
                    RelationMutationEmissionPath::TARGET_CURRENT => '__colCacheTargetArg',
                    RelationMutationEmissionPath::TARGET_LOOKUP => '__colCacheTargetLookupOldArg',
                };
                $resolved = $this->renderKeyArguments(
                    $plan->arguments, $plan->map, $prefix, $counter,
                );
                [$prepare, $evict, $captures] = $this->l2CacheSyncRenderer->renderKeyEviction(
                    $this->scope, $plan, $counter, $resolved, $setup,
                );
            }
            array_push($setup, ...$prepare);
            array_push($action, ...$evict);
            array_push($captureVars, ...$captures);
        }

        return [$setup, $action, $captureVars, $snapshots];
    }

    /**
     * @return array{string[], string[], string[]}
     */
    private function renderBatchRelationMutationCollectionCacheAction(
        BatchEvictionPlan $plan,
        string $items,
        int $counter,
    ): array {
        $relation = var_export($plan->relationId, true);
        $item = $this->scope->fresh('__colCacheBatchItem' . $counter);
        $keys = $this->scope->fresh('__colCacheBatchKeys' . $counter);
        $key = $this->scope->fresh('__colCacheBatchResolvedKey' . $counter);
        $setup = $action = [];
        $captures = [$keys];
        $oldKeys = $oldKey = null;
        // Finish every lookup before capturing the new keys. A SQL observer can edit earlier items.
        if ($plan->lookup !== null) {
            if ($plan->current !== null) {
                $oldKeys = $this->scope->fresh('__colCacheBatchOldKeys' . $counter);
                $oldKey = $this->scope->fresh('__colCacheBatchResolvedOldKey' . $counter);
                $captures[] = $oldKeys;
            }
            $previous = $this->renderBatchLookupKey(
                $plan->lookup, $plan->map, $item, '__colCacheBatchTargetLookupArg', $counter,
            );
            array_push($setup, ...$this->collectBatchKeys($plan, $items, $item, $previous, $oldKeys ?? $keys, $oldKey ?? $key));
        }
        if ($plan->current !== null) {
            $current = $this->renderBatchCurrentKey(
                $plan->current, $plan->map, $item, '__colCacheBatchTargetArg', $counter,
            );
            array_push($setup, ...$this->collectBatchKeys($plan, $items, $item, $current, $keys, $key));
        }
        $action[] = "foreach ({$keys} as {$key}) {";
        $action[] = "    \$this->l2CollectionCacheEvict({$relation}, {$key});";
        $action[] = '}';
        if ($oldKeys !== null) {
            $action[] = "foreach ({$oldKeys} as {$oldKey}) {";
            $action[] = "    if (!isset({$keys}[{$oldKey}])) {";
            $action[] = "        \$this->l2CollectionCacheEvict({$relation}, {$oldKey});";
            $action[] = '    }';
            $action[] = '}';
        }
        return [$setup, $action, $captures];
    }

    /**
     * @param ResolvedKey $resolved
     * @return list<string>
     */
    private function collectBatchKeys(
        BatchEvictionPlan $plan,
        string $items,
        string $item,
        array $resolved,
        string $keys,
        string $key,
    ): array {
        [$read, $values] = $resolved;
        $relation = var_export($plan->relationId, true);
        $lines = ["{$keys} = [];", "foreach ({$items} as {$item}) {"];
        foreach ($read as $line) {
            $lines[] = '    ' . $line;
        }
        $expression = $this->l2CacheSyncRenderer->keyExpression($relation, $plan->order, $values);
        $lines[] = "    {$key} = {$expression};";
        if ($plan->requiresCurrentOwner()) {
            $lines[] = "    if ({$key} === null) {";
            $lines[] = "        throw new \\UnexpectedValueException('Missing batch owner for ' . {$relation});";
            $lines[] = '    }';
            $lines[] = "    {$keys}[{$key}] = {$key};";
        } else {
            $lines[] = "    if ({$key} !== null) {";
            $lines[] = "        {$keys}[{$key}] = {$key};";
            $lines[] = '    }';
        }
        $lines[] = '}';
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderIterableParamSnapshotSetup(string $paramName, string $snapshotVar, int $counter): array
    {
        $paramVar = '$' . $paramName;
        $sourceVar = $this->scope->fresh('__colCacheBatchSource' . $counter);

        return [
            "{$snapshotVar} = [];",
            "if (is_iterable({$paramVar})) {",
            "    foreach ({$paramVar} as {$sourceVar}) {",
            "        if (!is_object({$sourceVar})) {",
            "            throw new \\UnexpectedValueException('Expected an object in batch {$paramName}');",
            '        }',
            "        {$snapshotVar}[] = {$sourceVar};",
            '    }',
            '}',
        ];
    }

    /** @return ResolvedKey */
    private function renderBatchLookupKey(
        LookupOldKeyPlan $plan,
        ResultMapIr $resultMap,
        string $objectVar,
        string $varPrefix,
        int $counter,
    ): array {
        $expressions = [];
        foreach ($plan->source->arguments as $arg) {
            $expr = $this->paths->render(
                $this->context->mapping->objects->path($resultMap, $arg['property']), $objectVar, typeKnown: false,
            );
            $expressions[] = $expr;
        }

        return $this->l2CacheSyncRenderer->renderLookupKey($this->scope, $plan, $expressions, $varPrefix, $counter);
    }

    /** @return ResolvedKey */
    private function renderKeyArguments(
        StatementKeyPlan $plan,
        ResultMapIr $resultMap,
        string $varPrefix,
        int $counter,
    ): array {
        $expressions = [];
        foreach ($plan->paramSources as $source) {
            $param = $source['sourceParam'] === GraphArgument::ENTITY ? '$entity' : '$' . $source['sourceParam'];
            $expressions[] = match ($source['sourceKind']) {
                KeySourceKind::SCALAR_PARAM => $param,
                KeySourceKind::RESULT_MAP_OBJECT_READ => $this->paths->render(
                    $this->context->mapping->objects->path($resultMap, $source['property']), $param,
                ),
                KeySourceKind::WRITE_MAP_OBJECT_READ => $this->paths->render(
                    $source['writePath'] ?? throw new \LogicException("Missing write path for {$param}"), $param,
                ),
            };
        }
        if ($plan->lookup !== null) {
            return $this->l2CacheSyncRenderer->renderLookupKey($this->scope, $plan->lookup, $expressions, $varPrefix, $counter);
        }

        $setup = $argVars = [];
        foreach ($expressions as $index => $expr) {
            $argVar = $this->scope->fresh($varPrefix . $counter . '_' . $index);
            $setup[] = "{$argVar} = {$expr};";
            $argVars[$plan->paramSources[$index]['paramName']] = $argVar;
        }
        return [$setup, $argVars];
    }

    /** @return ResolvedKey */
    private function renderBatchCurrentKey(
        CurrentKeyPlan $plan,
        ResultMapIr $resultMap,
        string $objectVar,
        string $varPrefix,
        int $counter,
    ): array {
        $setup = [];
        $argVars = [];

        foreach (array_keys($plan->paramProperties) as $idx => $paramName) {
            $property = $plan->paramProperties[$paramName];

            $expr = $this->paths->render(
                $this->context->mapping->objects->path($resultMap, $property), $objectVar, typeKnown: false,
            );

            $argVar = $this->scope->fresh($varPrefix . $counter . '_' . $idx);
            $setup[] = "{$argVar} = {$expr};";
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars];
    }
}
