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
final class CollectionMutationRenderer
{
    private readonly MappedPathRenderer $paths;
    /** @var array<string, array<string, array{string, ?string}>> Variable and optional condition that skips its read. */
    private array $prepared = [];
    /** @var array<string, string> Key expressions captured by the graph before preparing the write. */
    private array $graph = [];
    /** @var array<string, array<string, string>> SQL names accepted by a private graph helper. */
    private array $inherited = [];

    public function __construct(
        private readonly GeneratorContext $context,
        MappedStateRenderer $access,
        private readonly L2CacheSyncRenderer $l2CacheSyncRenderer,
        private readonly MethodScope $scope,
    ) {
        $this->paths = new MappedPathRenderer($access, $scope);
    }

    private function graphValue(int|string $source): string
    {
        return is_int($source) ? $this->scope->local('__keyPart' . $source) : '$__writeSnapshot[' . var_export($source, true) . ']';
    }

    /**
     * Use the exact key values already read by this method. Only the selected
     * statement's bindings cross the boundary to DataAccess.
     * @param array<string, GraphArgument|string> $arguments
     */
    public function expectedKeys(CompiledDml $statement, ?ResultMapIr $map = null, array $arguments = []): string
    {
        if ($statement->keyInputs === []) {
            return '';
        }
        $keys = $map === null ? [] : $this->context->mapping->writes->graphKeys[$statement->id][$map->getId()] ?? [];
        $values = [];
        foreach ($statement->keyInputs as $binding => $input) {
            $property = $input->property();
            $entity = ($arguments[$input->root] ?? null) === GraphArgument::ENTITY;
            $prepared = $entity && isset($keys[$binding])
                ? [$this->graphValue($keys[$binding]), null]
                : $this->prepared[$entity ? 'entity' : $input->root][$property] ?? null;
            if ($prepared !== null) {
                [$variable, $skip] = $prepared;
                $value = var_export($binding, true) . ' => ' . $variable;
                // With a complete snapshot the WHERE fallback was never evaluated.
                $values[] = $skip === null ? $value : "...({$skip} ? [] : [{$value}])";
            }
        }
        $inherited = $this->inherited !== [] ? $this->scope->local('__expectedKeys') : null;
        if ($values === []) {
            return $inherited === null ? '' : ', ' . $inherited;
        }
        return ', ' . ($inherited === null ? '' : $inherited . ' + ') . '[' . implode(', ', $values) . ']';
    }

    /**
     * @return array{string[], string[], array<string, string>, string[]} Setup, cache actions, batch inputs and hook registration.
     */
    public function renderDirect(CompiledDml $statement): array
    {
        if ($statement->helper !== null && $statement->invalidatesLookups) {
            foreach ($this->context->mapping->writes->graphKeys[$statement->id] ?? [] as $keys) {
                foreach ($keys as $binding => $_) {
                    $input = $statement->keyInputs[$binding];
                    $this->inherited[$input->root][$input->property()] = $binding;
                }
            }
        }
        $reads = [];
        [$ownerSetup, $ownerAction, $ownerCaptureVars, $ownerChanges] = $this->renderCrud(
            $statement->direct->owners, $reads, '$fields', $statement,
        );
        [$relationSetup, $relationAction, $relationCaptureVars, $snapshots, $batchChanges] = $this->renderRelations($statement);
        [$targetSetup, $targetAction, $targetCaptureVars, $targetChanges] = $this->renderCrud(
            $statement->direct->targets, $reads, '$fields', $statement,
        );

        $setup = array_merge($reads, $ownerSetup, $relationSetup, $targetSetup);
        $action = array_merge($ownerAction, $relationAction, $targetAction);
        $captureVars = array_merge($ownerCaptureVars, $relationCaptureVars, $targetCaptureVars);
        $immediate = [...$ownerChanges, ...$batchChanges, ...$targetChanges];
        foreach ($statement->direct->collectionKeys as $relation => $keys) {
            $literal = var_export($relation, true);
            if ($keys === null) {
                $action[] = "\$this->l2CollectionCacheEvictRelationRegion({$literal});";
                continue;
            }
            $bound = $this->scope->local('__bound');
            $args = array_map(static fn(string $name) => "{$bound}['{$name}']", $keys);
            [$key, $compute, $evict] = $this->l2CacheSyncRenderer->currentKeyEviction(
                $this->scope, $relation, array_keys($keys), $args, count($captureVars) + 1,
            );
            $captureVars[] = $key;
            $immediate[] = $compute;
            array_push($action, ...$evict);
        }

        if ($action === []) {
            return [[], [], [], []];
        }

        $captures = array_values(array_unique($captureVars));
        $hooks = $this->scope->local('__cacheTx');
        if ($statement->trackedBulk !== null) {
            // Pin the callback before the first client call. A listener that ends
            // the scope must never leave an eviction for the next transaction.
            // Only the compact key sets survive a normal return or exception.
            $changed = $this->scope->local('__changed');
            $defer = $this->l2CacheSyncRenderer->afterCommit($action, $captures, $hooks, $changed);
            $inline = array_map(static fn(string $line): string => '    ' . $line, $action);
            return [
                $setup, [...$immediate, "if ({$hooks} === null) {", ...$inline, '}'], $snapshots,
                $defer,
            ];
        }
        return [
            $setup,
            $this->l2CacheSyncRenderer->renderSyncAction($immediate, $action, $captures, $hooks),
            $snapshots,
            [],
        ];
    }

    /** @return array{string[], string[]} */
    public function renderGraph(ResultMapIr $map, WriteOperationPlan $operation, ?string $fields): array
    {
        foreach ($operation->steps as $step) {
            foreach ($this->context->mapping->writes->graphKeys[$step->statementId][$map->getId()] ?? [] as $binding => $source) {
                $input = $this->context->mapping->dml($step->statementId)->keyInputs[$binding];
                $this->graph[$input->property()] = $this->graphValue($source);
            }
        }
        $reads = [];
        if ($operation->readsCollectionSnapshot) {
            $type = $this->context->identityTypeLiteral($map);
            $reads[] = "\$__collectionSnapshot = \$this->snapshotStore->get({$type}, \$__key);";
        }
        [$setup, $action, $captures] = $this->renderCrud($operation->evictions, $reads, $fields);

        return [
            [...$reads, ...$setup],
            $this->l2CacheSyncRenderer->renderSyncAction(
                [], $action, $captures, $this->scope->local('__cacheTx'),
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
                $plan->current, $map, $prefix . 'Arg', $counter, remember: true,
            );

            $effect = $statement?->collectionSnapshot($plan) ?? SnapshotAction::NONE;
            [$snapshot, $remove, $identity] = $this->prepareSnapshot($plan, $statement, $counter, $reads);
            $previous = $plan->snapshotFields === null ? null : $this->l2CacheSyncRenderer->renderSnapshotKey(
                $this->scope, $plan->snapshotFields, $snapshot, $prefix . 'OldArg', $counter,
            );
            $recovery = $plan->recovery === null ? null : $this->renderKeyArguments(
                $plan->recovery, $map, $prefix . ($plan->lookup === null ? 'WhereArg' : 'LookupOldArg'), $counter,
                remember: $statement === null || $statement->keyInputs !== [],
                identity: $identity,
                skip: $previous['known'] ?? null,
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
                $changes[] = "if ({$snapshot} !== null && ({$oldKey} !== {$currentKey} || {$currentKey} === \\Archetype\\Cache\\CollectionCacheKey::EVICT_REGION)) {";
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
     * @return array{string, ?string, array<string, string>} Snapshot, optional removal and ID variables by column.
     */
    private function prepareSnapshot(CrudEvictionPlan $plan, ?CompiledDml $statement, int $counter, array &$reads): array
    {
        $map = $plan->map;
        if ($statement === null || $statement->singleRow?->map === $map) {
            $parts = [];
            foreach ($map->getIdColumns() as $index => $column) {
                $parts[$column] = $this->scope->local('__keyPart' . $index);
            }
            return [$statement === null ? '$__collectionSnapshot' : $this->scope->local('__original'), null, $parts];
        }
        if ($plan->identity === null) {
            return ['null', null, []];
        }

        [$parts, $values] = $this->renderKeyArguments($plan->identity, $map, '__targetKeyPart', $counter, remember: true);
        array_push($reads, ...$parts);
        $key = $this->scope->fresh('__targetKey' . $counter);
        $type = $this->context->identityTypeLiteral($map);
        $reads[] = "{$key} = " . $this->context->renderKeyExpr(array_values($values)) . ';';
        $snapshot = 'null';
        if ($plan->snapshotFields !== null) {
            $snapshot = $this->scope->fresh('__targetSnapshot' . $counter);
            $reads[] = "{$snapshot} = {$key} !== null ? \$this->snapshotStore->get({$type}, {$key}) : null;";
        }
        return [$snapshot, "\$this->snapshotStore->remove({$type}, {$key}, {$this->scope->local('__tx')});", $values];
    }

    /**
     * @return array{string[], string[], string[], array<string, string>, string[]}
     */
    private function renderRelations(CompiledDml $statement): array
    {
        $plans = $statement->direct->relations;
        $setup = $current = $action = $captureVars = $changes = [];
        $snapshots = [];
        foreach ($plans as $index => $plan) {
            $counter = $index + 1;
            if ($plan instanceof BatchEvictionPlan) {
                $name = $plan->batchParam;
                if (!isset($snapshots[$name])) {
                    // A one-shot input must be read once for both cache keys and the SQL call.
                    $snapshots[$name] = $this->scope->fresh('__colCacheBatchItems' . $counter);
                    array_push($setup, ...$this->renderIterableParamSnapshotSetup($statement, $name, $snapshots[$name], $counter));
                }
                [$prepare, $evict, $captures] = $this->renderBatchRelationMutationCollectionCacheAction(
                    $statement, $plan, $snapshots[$name], $index, $current, $changes,
                );
            } else {
                $prefix = match ($plan->path) {
                    RelationMutationEmissionPath::OWNER_CURRENT => '__colCacheArg',
                    RelationMutationEmissionPath::TARGET_CURRENT => '__colCacheTargetArg',
                    RelationMutationEmissionPath::TARGET_LOOKUP => '__colCacheTargetLookupOldArg',
                };
                $resolved = $this->renderKeyArguments(
                    $plan->arguments, $plan->map, $prefix, $counter, remember: $statement->keyInputs !== [],
                );
                [$prepare, $evict, $captures] = $this->l2CacheSyncRenderer->renderKeyEviction(
                    $this->scope, $plan, $counter, $resolved, $setup,
                );
            }
            array_push($setup, ...$prepare);
            array_push($action, ...$evict);
            array_push($captureVars, ...$captures);
        }

        // Complete all old-owner reads, including other relations, before
        // collecting the current owners that SQL will actually bind.
        return [[...$setup, ...$current], $action, $captureVars, $snapshots, $changes];
    }

    /**
     * @param string[] $current
     * @param string[] $changes
     * @return array{string[], string[], string[]}
     */
    private function renderBatchRelationMutationCollectionCacheAction(
        CompiledDml $statement,
        BatchEvictionPlan $plan,
        string $items,
        int $index,
        array &$current,
        array &$changes,
    ): array {
        $counter = $index + 1;
        $perItem = $statement->trackedBulk !== null;
        $relation = var_export($plan->relationId, true);
        $item = $this->scope->fresh('__colCacheBatchItem' . $counter);
        $keys = $this->scope->fresh('__colCacheBatchKeys' . $counter);
        $key = $this->scope->fresh('__colCacheBatchResolvedKey' . $counter);
        $setup = ["{$keys} = [];"];
        $sources = [];
        $position = $plan->unchanged !== [] || isset($statement->trackedBulk->lookupIds[$index])
            ? $this->scope->fresh('__lookupPosition') : null;
        if ($plan->lookup !== null) {
            $sources['lookup'] = $this->renderBatchLookupKey(
                $statement, $plan->lookup, $plan->map, $item, $index, $position,
            );
        }
        if ($plan->current !== null) {
            $sources['current'] = $this->renderBatchCurrentKey(
                $statement, $plan->current, $plan->map, $item, $index,
            );
        }
        if (isset($sources['lookup'], $sources['current'])) {
            foreach ($plan->unchanged as $name) {
                $prior = $this->scope->fresh('__priorOwnerPart');
                $setup[] = "{$prior} = [];";
                $sources['lookup'][0][] = "{$prior}[] = {$sources['lookup'][1][$name]};";
                $sources['current'][1][$name] = "{$prior}[{$position}]";
            }
        }
        $positions = [];
        foreach ($sources as $kind => $source) {
            $byItem = null;
            if ($perItem) {
                $byItem = $this->scope->fresh('__colCacheByItem' . $counter . '_' . count($positions));
                $positions[] = $byItem;
                $setup[] = "{$byItem} = [];";
            }
            $as = $position !== null && ($kind === 'lookup' || $plan->unchanged !== []) ? "{$position} => {$item}" : $item;
            $collect = $this->collectBatchKeys($plan, $items, $as, $source, $keys, $key, $byItem);
            if ($kind === 'lookup') {
                array_push($setup, ...$collect);
            } else {
                array_push($current, ...$collect);
            }
        }
        if ($perItem) {
            // The successful case already has the union. Only a partial result
            // needs to rebuild it from the affected positions.
            $written = $this->scope->local('__written');
            $index = $this->scope->fresh('__position');
            $changes[] = "if (count({$written}) !== count({$items})) {";
            $changes[] = "    {$keys} = [];";
            $changes[] = "    foreach ({$written} as {$index} => {$this->scope->fresh('_')}) {";
            foreach ($positions as $set) {
                $changes[] = "        if (isset({$set}[{$index}])) {";
                $changes[] = "            {$keys}[{$set}[{$index}]] = {$set}[{$index}];";
                $changes[] = '        }';
            }
            $changes[] = '    }';
            $changes[] = '}';
        }
        $region = '\Archetype\Cache\CollectionCacheKey::EVICT_REGION';
        $action = [
            "if (isset({$keys}[{$region}])) {",
            "    \$this->l2CollectionCacheEvict({$relation}, {$region});",
            '} else {',
            "    foreach ({$keys} as {$key}) {",
            "        \$this->l2CollectionCacheEvict({$relation}, {$key});",
            '    }',
            '}',
        ];
        return [$setup, $action, [$keys]];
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
        ?string $byItem,
    ): array {
        [$read, $values] = $resolved;
        $relation = var_export($plan->relationId, true);
        $lines = ["foreach ({$items} as {$item}) {"];
        foreach ($read as $line) {
            $lines[] = '    ' . $line;
        }
        $expression = $this->l2CacheSyncRenderer->keyExpression($plan->relationId, $plan->order, $values);
        $lines[] = "    {$key} = {$expression};";
        if ($plan->requiresCurrentOwner()) {
            $missing = implode(' || ', array_map(static fn(string $value): string => "{$value} === null", $values));
            $lines[] = "    if ({$missing}) {";
            $lines[] = "        throw new \\UnexpectedValueException('Missing batch owner for ' . {$relation});";
            $lines[] = '    }';
        }
        if ($byItem !== null) {
            // Keep one normalized string per distinct owner, even for a large batch.
            $lines[] = "    {$byItem}[] = {$key} === null ? null : ({$keys}[{$key}] ??= {$key});";
        } elseif ($plan->requiresCurrentOwner()) {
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
    private function renderIterableParamSnapshotSetup(
        CompiledDml $statement,
        string $paramName,
        string $snapshotVar,
        int $counter,
    ): array
    {
        $paramVar = '$' . $paramName;
        $sourceVar = $this->scope->fresh('__colCacheBatchSource' . $counter);
        // A lookup can invoke a SQL observer that changes a later item's ID.
        // Use the original IDs for all lookups and compare them with the final bindings.
        $capture = [];
        foreach ($statement->trackedBulk->lookupIds ?? [] as $index => $slots) {
            $relation = $statement->direct->relations[$index];
            if (!$relation instanceof BatchEvictionPlan || $relation->batchParam !== $paramName) {
                continue;
            }
            foreach ($slots as $part => $slot) {
                $arg = $relation->lookup->source->arguments[$part];
                $expr = $this->paths->render(
                    $this->context->mapping->objects->path($relation->map, $arg['property']), $sourceVar, typeKnown: false,
                );
                // The graph may have captured the raw identity before entering
                // this helper. A direct one-shot input supplies its own IDs.
                $capture[] = "        {$this->scope->local('__bulkKeys')}[{$slot}][count({$snapshotVar})] ??= {$expr};";
            }
        }

        return [
            "{$snapshotVar} = [];",
            "if (is_iterable({$paramVar})) {",
            "    foreach ({$paramVar} as {$sourceVar}) {",
            "        if (!is_object({$sourceVar})) {",
            "            throw new \\UnexpectedValueException('Expected an object in batch {$paramName}');",
            '        }',
            ...$capture,
            "        {$snapshotVar}[] = {$sourceVar};",
            '    }',
            '}',
        ];
    }

    /** @return ResolvedKey */
    private function renderBatchLookupKey(
        CompiledDml $statement,
        LookupOldKeyPlan $plan,
        ResultMapIr $resultMap,
        string $objectVar,
        int $index,
        ?string $position,
    ): array {
        $expressions = [];
        foreach ($plan->source->arguments as $part => $arg) {
            $slot = $statement->trackedBulk->lookupIds[$index][$part] ?? null;
            $expressions[] = $slot !== null
                ? "{$this->scope->local('__bulkKeys')}[{$slot}][{$position}]"
                : $this->paths->render(
                    $this->context->mapping->objects->path($resultMap, $arg['property']), $objectVar, typeKnown: false,
                );
        }

        return $this->l2CacheSyncRenderer->renderLookupKey(
            $this->scope, $plan, $expressions, '__colCacheBatchTargetLookupArg', $index + 1,
        );
    }

    /**
     * @param array<string, string> $identity Use the snapshot's exact ID in lookup parameter order.
     * @return ResolvedKey
     */
    private function renderKeyArguments(
        StatementKeyPlan $plan,
        ResultMapIr $resultMap,
        string $varPrefix,
        int $counter,
        bool $remember = false,
        array $identity = [],
        ?string $skip = null,
    ): array {
        $expressions = [];
        foreach ($plan->paramSources as $index => $source) {
            if ($plan->lookup !== null && $identity !== []) {
                $expressions[] = $identity[$plan->lookup->source->arguments[$index]['column']];
                continue;
            }
            $root = $source['sourceParam'] === GraphArgument::ENTITY ? 'entity' : $source['sourceParam'];
            $property = $source['property'];
            if ($remember && $source['sourceParam'] === GraphArgument::ENTITY && isset($this->graph[$property])) {
                $expressions[] = $this->graph[$property];
                continue;
            }
            $param = '$' . $root;
            $read = match ($source['sourceKind']) {
                KeySourceKind::SCALAR_PARAM => $param,
                KeySourceKind::RESULT_MAP_OBJECT_READ => $this->paths->render(
                    $this->context->mapping->objects->path($resultMap, $source['property']), $param,
                ),
                KeySourceKind::WRITE_MAP_OBJECT_READ => $this->paths->render(
                    $source['writePath'] ?? throw new \LogicException("Missing write path for {$param}"), $param,
                ),
            };
            if ($remember && isset($this->inherited[$root][$property])) {
                $key = var_export($this->inherited[$root][$property], true);
                $keys = $this->scope->local('__expectedKeys');
                $read = "array_key_exists({$key}, {$keys}) ? {$keys}[{$key}] : {$read}";
            }
            if ($remember && $plan->lookup !== null && $property !== null) {
                // No snapshot ID exists. Keep the raw value before the lookup
                // adapts it to its method signature (e.g. numeric string to int).
                $raw = $this->scope->fresh('__lookupId' . $counter . '_' . $index);
                $this->prepared[$root][$property] = [$raw, $skip];
                $read = "{$raw} = {$read}";
            }
            $expressions[] = $read;
        }
        if ($plan->lookup !== null) {
            return $this->l2CacheSyncRenderer->renderLookupKey($this->scope, $plan->lookup, $expressions, $varPrefix, $counter);
        }

        $setup = $argVars = [];
        foreach ($expressions as $index => $expr) {
            $argVar = $this->scope->fresh($varPrefix . $counter . '_' . $index);
            $setup[] = "{$argVar} = {$expr};";
            $source = $plan->paramSources[$index];
            $argVars[$source['paramName']] = $argVar;
            if ($remember && $source['property'] !== null) {
                $param = $source['sourceParam'] === GraphArgument::ENTITY ? 'entity' : $source['sourceParam'];
                $this->prepared[$param][$source['property']] = [$argVar, $skip];
            }
        }
        return [$setup, $argVars];
    }

    /** @return ResolvedKey */
    private function renderBatchCurrentKey(
        CompiledDml $statement,
        CurrentKeyPlan $plan,
        ResultMapIr $resultMap,
        string $objectVar,
        int $index,
    ): array {
        $setup = [];
        $argVars = [];

        foreach (array_keys($plan->paramProperties) as $idx => $paramName) {
            $property = $plan->paramProperties[$paramName];

            $expr = $this->paths->render(
                $this->context->mapping->objects->path($resultMap, $property), $objectVar, typeKnown: false,
            );

            $argVar = $this->scope->fresh('__colCacheBatchTargetArg' . ($index + 1) . '_' . $idx);
            $setup[] = "{$argVar} = {$expr};";
            $slot = $statement->trackedBulk->owners[$index][$idx] ?? null;
            if ($slot !== null) {
                $setup[] = "{$this->scope->local('__bulkKeys')}[{$slot}][] = {$argVar};";
            }
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars];
    }
}
