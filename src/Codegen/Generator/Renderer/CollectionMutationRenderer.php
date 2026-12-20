<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Planning\BatchEmissionPath;
use Archetype\Codegen\Planning\BatchEvictionPlan;
use Archetype\Codegen\Planning\CrudSide;
use Archetype\Codegen\Planning\CurrentKeyPlan;
use Archetype\Codegen\Planning\DirectWritePlan;
use Archetype\Codegen\Planning\KeySourceKind;
use Archetype\Codegen\Planning\LookupOldKeyPlan;
use Archetype\Codegen\Planning\RelationMutationEmissionPath;
use Archetype\Codegen\Planning\SnapshotAction;
use Archetype\Codegen\Planning\StatementKeyPlan;

/**
 * @phpstan-import-type ResolvedKey from L2CacheSyncRenderer
 */
final readonly class CollectionMutationRenderer
{
    private MappedPathRenderer $paths;

    public function __construct(
        private GeneratorContext $context,
        MappedStateRenderer $access,
        private DirectWritePlan $writes,
        private L2CacheSyncRenderer $l2CacheSyncRenderer,
        private MethodScope $scope,
    ) {
        $this->paths = new MappedPathRenderer($context, $access, $scope);
    }

    /**
     * @return array{string[], string[], array<string, string>} Setup, cache actions and batch inputs to forward.
     */
    public function render(StatementIr $statement, MapperIr $mapper): array
    {
        [$ownerSetup, $ownerAction, $ownerCaptureVars, $ownerChanges] = $this->renderCrudCollectionCacheActions(
            $statement,
            $mapper,
            CrudSide::OWNER,
        );
        [$relationSetup, $relationAction, $relationCaptureVars, $snapshots] = $this->renderRelationMutationCollectionCacheActions(
            $statement,
            $mapper
        );
        [$targetSetup, $targetAction, $targetCaptureVars, $targetChanges] = $this->renderCrudCollectionCacheActions(
            $statement,
            $mapper,
            CrudSide::TARGET,
        );

        $setup = array_merge($ownerSetup, $relationSetup, $targetSetup);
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
                $immediate, $action, $captures, $statement->getClient(), $this->scope->local('__cacheTx'),
            ),
            $snapshots,
        ];
    }

    /**
     * @return array{string[], string[], string[], string[]} Before SQL, after commit, captures and local snapshot changes.
     */
    private function renderCrudCollectionCacheActions(StatementIr $statement, MapperIr $mapper, CrudSide $side): array
    {
        $owner = $side === CrudSide::OWNER;
        $plans = $owner
            ? ($this->writes->owners[$statement->getId()] ?? [])
            : ($this->writes->targets[$statement->getId()] ?? []);
        $setup = $action = $captureVars = $changes = [];
        $prefix = $owner ? '__colCacheOwner' : '__colCacheTarget';
        $counter = 0;
        foreach ($plans as $plan) {
            $counter++;
            $map = $plan->map;
            $current = $plan->current === null ? null : $this->renderKeyArguments(
                $plan->current, $mapper, $map, $prefix . 'Arg', $counter,
            );
            $old = null;
            $key = $this->scope->fresh('__targetKey' . $counter);
            $snapshot = $this->scope->fresh('__targetSnapshot' . $counter);
            $type = $this->context->identityTypeLiteral($map);
            if ($plan->identity !== null) {
                [$parts, $values] = $this->renderKeyArguments($plan->identity, $mapper, $map, '__targetKeyPart', $counter);
                array_push($setup, ...$parts);
                $setup[] = "{$key} = " . $this->context->renderKeyExpr(array_values($values)) . ';';
                if ($plan->snapshotFields !== null) {
                    $old = $this->l2CacheSyncRenderer->renderSnapshotKey(
                        $this->scope, $plan->snapshotFields, $snapshot, $prefix . 'OldArg', $counter,
                    );
                    $read = "{$snapshot} = {$key} !== null ? \$this->snapshotStore->get({$type}, {$key}) : null;";
                    array_unshift($old[0], $read);
                }
            }

            $where = $lookup = null;
            if ($plan->recovery !== null) {
                if ($plan->lookup !== null) {
                    $lookup = $this->renderKeyArguments(
                        $plan->recovery, $mapper, $map, $prefix . 'LookupOldArg', $counter, $plan->lookup,
                    );
                } else {
                    $where = $this->renderKeyArguments($plan->recovery, $mapper, $map, $prefix . 'WhereArg', $counter);
                }
            }

            [$prepare, $evict, $captures, $changed] = $this->l2CacheSyncRenderer->renderCrudEviction(
                $this->scope, $plan->emission, $plan->relationId, $plan->order, $counter, $current, $old, $where, $lookup,
            );
            array_push($setup, ...$prepare);
            array_push($action, ...$evict);
            array_push($captureVars, ...$captures);

            if ($plan->snapshot === SnapshotAction::NONE) {
                continue;
            }
            $remove = "\$this->snapshotStore->remove({$type}, {$key}, {$this->scope->local('__cacheTx')});";
            if ($plan->snapshot === SnapshotAction::REMOVE) {
                $changes[] = $remove;
            } elseif ($plan->snapshot === SnapshotAction::REMOVE_IF_KEY_CHANGED) {
                $changes[] = "if ({$snapshot} !== null && {$changed}) {";
                $changes[] = '    ' . $remove;
                $changes[] = '}';
            }
        }

        return [$setup, $action, $captureVars, $changes];
    }

    /**
     * @return array{string[], string[], string[], array<string, string>}
     */
    private function renderRelationMutationCollectionCacheActions(StatementIr $statement, MapperIr $mapper): array
    {
        $plans = $this->writes->relations[$statement->getId()] ?? [];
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
                    $mapper, $plan, $snapshots[$name], $counter,
                );
            } else {
                $prefix = match ($plan->path) {
                    RelationMutationEmissionPath::OWNER_CURRENT => '__colCacheArg',
                    RelationMutationEmissionPath::TARGET_CURRENT => '__colCacheTargetArg',
                    RelationMutationEmissionPath::TARGET_LOOKUP => '__colCacheTargetLookupOldArg',
                };
                $resolved = $this->renderKeyArguments(
                    $plan->arguments, $mapper, $plan->map, $prefix, $counter, $plan->lookup,
                );
                [$prepare, $evict, $captures] = $this->l2CacheSyncRenderer->renderKeyEviction(
                    $this->scope, $plan->relationId, $plan->order, $counter, $resolved,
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
        MapperIr $mapper,
        BatchEvictionPlan $batchPlan,
        string $batchParamVar,
        int $counter
    ): array {
        $relationId = $batchPlan->relationId;
        $relationIdLiteral = var_export($relationId, true);
        $targetMap = $batchPlan->map;
        $paramOrder = $batchPlan->order;
        $mutationType = $batchPlan->mutationType;
        $itemVar = $this->scope->fresh('__colCacheBatchItem' . $counter);
        $fallbackVar = $this->scope->fresh('__colCacheBatchFallback' . $counter);
        $itemHasNullVar = $this->scope->fresh('__colCacheBatchHasNull' . $counter);
        $keysVar = $this->scope->fresh('__colCacheBatchKeys' . $counter);
        $oldKeysVar = $this->scope->fresh('__colCacheBatchOldKeys' . $counter);
        $resolvedKeyVar = $this->scope->fresh('__colCacheBatchResolvedKey' . $counter);
        $resolvedOldKeyVar = $this->scope->fresh('__colCacheBatchResolvedOldKey' . $counter);
        $currentResolved = $batchPlan->current === null ? null : $this->renderBatchCurrentKey(
            $batchPlan->current, $mapper, $targetMap, $itemVar, '__colCacheBatchTargetArg', $counter,
        );
        $lookupResolved = $batchPlan->lookup === null ? null : $this->renderBatchLookupKey(
            $batchPlan->lookup, $mapper, $targetMap, $itemVar, '__colCacheBatchTargetLookupArg', $counter,
        );

        $setup = [];
        $setup[] = "{$fallbackVar} = false;";
        $setup[] = "{$keysVar} = [];";
        if ($batchPlan->path === BatchEmissionPath::UPDATE_DUAL) {
            $setup[] = "{$oldKeysVar} = [];";
        }
        $setup[] = "foreach ({$batchParamVar} as {$itemVar}) {";

        // Emit based on planner's strategy — runtime null guards stay here
        match ($batchPlan->path) {
            BatchEmissionPath::UPDATE_DUAL => (function () use (
                &$setup, $currentResolved, $lookupResolved,
                $relationId, $mutationType, $paramOrder,
                $itemHasNullVar, $fallbackVar, $keysVar, $oldKeysVar,
                $resolvedKeyVar, $resolvedOldKeyVar, $relationIdLiteral, $counter,
            ): void {
                [$currentItemSetup, $currentArgVars] = $currentResolved;
                [$lookupItemSetup, $lookupArgVars] = $lookupResolved;
                foreach ($currentItemSetup as $line) {
                    $setup[] = '    ' . $line;
                }
                foreach ($lookupItemSetup as $line) {
                    $setup[] = '    ' . $line;
                }
                $setup[] = "    {$itemHasNullVar} = false;";
                foreach ($paramOrder as $paramName) {
                    $currentArgVar = $currentArgVars[$paramName] ?? null;
                    $lookupArgVar = $lookupArgVars[$paramName] ?? null;
                    if (!is_string($currentArgVar) || $currentArgVar === '' || !is_string($lookupArgVar) || $lookupArgVar === '') {
                        throw new \RuntimeException(
                            "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' requires deterministic old/new key args."
                        );
                    }
                    $setup[] = "    if ({$currentArgVar} === null || {$lookupArgVar} === null) {";
                    $setup[] = "        {$itemHasNullVar} = true;";
                    $setup[] = '    }';
                }
                $setup[] = "    if ({$itemHasNullVar}) {";
                $setup[] = "        {$fallbackVar} = true;";
                $setup[] = '        break;';
                $setup[] = '    }';
                foreach ($this->renderBatchCollectionCacheKeySetCaptureSetup(
                    $relationIdLiteral, $keysVar, $resolvedKeyVar,
                    $paramOrder, $currentArgVars, $counter, 4,
                ) as $line) {
                    $setup[] = $line;
                }
                foreach ($this->renderBatchCollectionCacheKeySetCaptureSetup(
                    $relationIdLiteral, $oldKeysVar, $resolvedOldKeyVar,
                    $paramOrder, $lookupArgVars, $counter, 4, old: true,
                ) as $line) {
                    $setup[] = $line;
                }
            })(),

            BatchEmissionPath::UPDATE_STABLE_CURRENT, BatchEmissionPath::SINGLE_CURRENT => $this->emitBatchSingleKeySetLoop(
                $setup, $currentResolved, $relationId, $mutationType,
                $paramOrder, $itemHasNullVar, $fallbackVar, $keysVar,
                $resolvedKeyVar, $relationIdLiteral, $counter, 'current-key',
            ),

            BatchEmissionPath::UPDATE_STABLE_LOOKUP, BatchEmissionPath::SINGLE_LOOKUP => $this->emitBatchSingleKeySetLoop(
                $setup, $lookupResolved, $relationId, $mutationType,
                $paramOrder, $itemHasNullVar, $fallbackVar, $keysVar,
                $resolvedKeyVar, $relationIdLiteral, $counter, 'lookup-key',
            ),
        };
        $setup[] = '}';

        $action = [];
        $action[] = "if ({$fallbackVar}) {";
        $action[] = "    throw new \\RuntimeException('Cached collection relation {$relationId} batch mutation {$mutationType} requires non-null deterministic key values.');";
        $action[] = '} else {';
        $action[] = "    foreach (array_keys({$keysVar}) as {$resolvedKeyVar}) {";
        $action[] = "        \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$resolvedKeyVar});";
        $action[] = '    }';
        if ($batchPlan->path === BatchEmissionPath::UPDATE_DUAL) {
            $action[] = "    foreach (array_keys({$oldKeysVar}) as {$resolvedOldKeyVar}) {";
            $action[] = "        if (!isset({$keysVar}[{$resolvedOldKeyVar}])) {";
            $action[] = "            \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$resolvedOldKeyVar});";
            $action[] = '        }';
            $action[] = '    }';
        }
        $action[] = '}';

        $captureVars = [$fallbackVar, $keysVar];
        if ($batchPlan->path === BatchEmissionPath::UPDATE_DUAL) {
            $captureVars[] = $oldKeysVar;
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @param string[] $paramOrder
     * @param string[] $setup
     * @param array{string[],array<string,string>}|null $resolved
     */
    private function emitBatchSingleKeySetLoop(
        array &$setup,
        ?array $resolved,
        string $relationId,
        string $mutationType,
        array $paramOrder,
        string $itemHasNullVar,
        string $fallbackVar,
        string $keysVar,
        string $resolvedKeyVar,
        string $relationIdLiteral,
        int $counter,
        string $argKindLabel,
    ): void {
        [$itemSetup, $argVars] = $resolved;
        foreach ($itemSetup as $line) {
            $setup[] = '    ' . $line;
        }
        $setup[] = "    {$itemHasNullVar} = false;";
        foreach ($paramOrder as $paramName) {
            $argVar = $argVars[$paramName] ?? null;
            if (!is_string($argVar) || $argVar === '') {
                throw new \RuntimeException(
                    "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' requires deterministic {$argKindLabel} args."
                );
            }
            $setup[] = "    if ({$argVar} === null) {";
            $setup[] = "        {$itemHasNullVar} = true;";
            $setup[] = '    }';
        }
        $setup[] = "    if ({$itemHasNullVar}) {";
        $setup[] = "        {$fallbackVar} = true;";
        $setup[] = '        break;';
        $setup[] = '    }';
        foreach ($this->renderBatchCollectionCacheKeySetCaptureSetup(
            $relationIdLiteral, $keysVar, $resolvedKeyVar,
            $paramOrder, $argVars, $counter, 4,
        ) as $line) {
            $setup[] = $line;
        }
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
            "        {$snapshotVar}[] = {$sourceVar};",
            '    }',
            '}',
        ];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderBatchCollectionCacheKeySetCaptureSetup(
        string $relationIdLiteral,
        string $keysVar,
        string $keyVar,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0,
        bool $old = false,
    ): array {
        $pad = str_repeat(' ', $indent);
        $paramsVar = $this->scope->fresh(($old ? '__colCacheOldParams' : '__colCacheParams') . $counter);
        $lines = [];
        $lines[] = "{$pad}{$paramsVar} = [];";
        foreach ($paramOrder as $paramName) {
            $argVar = $argVars[$paramName];
            $paramNameLiteral = var_export($paramName, true);
            $lines[] = "{$pad}{$paramsVar}[{$paramNameLiteral}] = {$argVar};";
        }
        $lines[] = "{$pad}{$keyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$paramsVar});";
        $lines[] = "{$pad}if ({$keyVar} !== null) {";
        $lines[] = "{$pad}    {$keysVar}[{$keyVar}] = true;";
        $lines[] = "{$pad}}";

        return $lines;
    }

    /** @return ResolvedKey */
    private function renderBatchLookupKey(
        LookupOldKeyPlan $plan,
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $objectVar,
        string $varPrefix,
        int $counter,
    ): array {
        $expressions = [];
        foreach ($plan->lookupArgs as $arg) {
            $expr = $this->paths->render($mapper, $resultMap, $objectVar, $arg['property'], typeKnown: false);
            $expressions[] = "is_object({$objectVar}) ? ({$expr}) : null";
        }

        return $this->l2CacheSyncRenderer->renderLookupKey($this->scope, $plan, $expressions, $varPrefix, $counter);
    }

    /** @return ResolvedKey */
    private function renderKeyArguments(
        StatementKeyPlan $plan,
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $varPrefix,
        int $counter,
        ?LookupOldKeyPlan $lookup = null,
    ): array {
        $expressions = [];
        foreach ($plan->paramSources as $source) {
            $param = '$' . $source['sourceParam'];
            $expressions[] = match ($source['sourceKind']) {
                KeySourceKind::SCALAR_PARAM => $param,
                KeySourceKind::RESULT_MAP_OBJECT_READ => $this->paths->render(
                    $mapper, $resultMap, $param, $source['property'],
                ),
                KeySourceKind::WRITE_MAP_OBJECT_READ => $this->paths->render($mapper, null, $param, $source['property']),
            };
        }
        if ($lookup !== null) {
            return $this->l2CacheSyncRenderer->renderLookupKey($this->scope, $lookup, $expressions, $varPrefix, $counter);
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
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $objectVar,
        string $varPrefix,
        int $counter,
    ): array {
        $setup = [];
        $argVars = [];

        foreach (array_keys($plan->paramProperties) as $idx => $paramName) {
            $property = $plan->paramProperties[$paramName];

            $expr = $this->paths->render($mapper, $resultMap, $objectVar, $property, typeKnown: false);

            $argVar = $this->scope->fresh($varPrefix . $counter . '_' . $idx);
            $setup[] = "{$argVar} = is_object({$objectVar}) ? ({$expr}) : null;";
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars];
    }
}
