<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratedNames;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\Planner\BatchEmissionPath;
use Archetype\Codegen\Generator\Planner\BatchEvictionPlan;
use Archetype\Codegen\Generator\Planner\CrudSide;
use Archetype\Codegen\Generator\Planner\CurrentKeyPlan;
use Archetype\Codegen\Generator\Planner\DirectWritePlan;
use Archetype\Codegen\Generator\Planner\KeySourceKind;
use Archetype\Codegen\Generator\Planner\LookupOldKeyPlan;
use Archetype\Codegen\Generator\Planner\RelationMutationEmissionPath;
use Archetype\Codegen\Generator\Planner\StatementReadPlan;
use Archetype\Codegen\Generator\Planner\SnapshotAction;
use Archetype\Codegen\Generator\Planner\StatementKeyPlan;
use Archetype\Codegen\Generator\Planner\WriteGraphPlan;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/**
 * @phpstan-import-type ResolvedKey from L2CacheSyncRenderer
 */
final class MapperMethodRenderer
{
    private int $embeddableCounter = 0;
    private readonly ScalarSelectRenderer $scalars;
    private readonly MappedSelectRenderer $objects;

    public function __construct(
        private readonly GeneratorContext $context,
        RelationCodeRenderer $relationRenderer,
        private readonly DirectWritePlan $writes,
        private readonly L2CacheSyncRenderer $l2CacheSyncRenderer,
        IdentityMapRenderer $identityMapRenderer,
    ) {
        $this->scalars = new ScalarSelectRenderer($context);
        $this->objects = new MappedSelectRenderer($context, $relationRenderer, $identityMapRenderer);
    }

    public function render(
        StatementIr $statement,
        MapperIr $mapper,
        ?StatementReadPlan $read,
        string $objectConstructorShort,
        WriteGraphPlan $graph,
    ): string {
        $this->embeddableCounter = 0;
        $methodName = $statement->getId();
        [$signature, $args] = $this->context->renderStatementParameters($mapper, $statement);

        $returnDecl = $this->context->renderReturnDecl($statement);
        if ($statement->getKind() === StatementIr::KIND_SELECT) {
            if ($read === null) {
                throw new \LogicException("Missing read plan for '{$methodName}'");
            }
            return $read->map === null
                ? $this->scalars->render($statement, $signature, $args, $returnDecl, $read->stream)
                : $this->objects->render($statement, $read, $signature, $args, $returnDecl, $objectConstructorShort);
        }

        $body = $this->renderDmlBody($mapper, $statement, $args);
        if ($graph->invalidatesLookups) {
            $inner = '';
            $helper = $graph->dmlHelpers[$methodName] ?? null;
            if ($helper !== null) {
                $inner = <<<PHP


    private function {$helper}({$signature}){$returnDecl}
    {
{$body}
    }
PHP;
                $return = $statement->getReturnType() === 'void' ? '' : 'return ';
                $body = "        {$return}\$this->{$helper}({$args});";
            }
            $tx = GeneratedNames::localVariable($statement, '__tx');
            $client = var_export($statement->getClient(), true);
            $body = '    ' . str_replace("\n", "\n    ", $body);
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        {$tx} = \$this->dataAccess->transactionExecutor({$client});
        if ({$tx}->getLevel() > 0 && !{$tx} instanceof \\Archetype\\Database\\TransactionHookExecutor) {
            throw new \\LogicException('Direct writes with primary key lookup require transaction hooks.');
        }
        try {
{$body}
        } finally {
            \$this->invalidateLookups({$tx});
        }
    }{$inner}
PHP;
        }
        return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
{$body}
    }
PHP;
    }

    private function renderDmlBody(
        MapperIr $mapper,
        StatementIr $statement,
        string $args,
    ): string {
        $type = $statement->getReturnType() ?? 'mixed';
        $result = GeneratedNames::localVariable($statement, 'result');
        $returning = $statement->getReturning();
        [$before, $after] = $this->renderCollectionCacheSyncMutationParts($statement, $mapper);
        $writer = new CodeWriter(baseIndent: 8);
        $parameter = $statement->getSelectKey()?->getKeyFromParam();
        $provided = $parameter === null ? null : $this->renderScalarKey($writer, $statement, '$' . $parameter);
        $writer->addLines($before);
        $checkCount = $after !== [] && $statement->getKind() !== StatementIr::KIND_INSERT;
        $assign = $type === 'void' && $returning === null && !$checkCount ? '' : "{$result} = ";
        $writer->line("{$assign}\$this->dataAccess->{$statement->getId()}({$args});");
        if ($checkCount) {
            $writer->line("if ({$result}['rowCount'] > 0) {");
            $writer->indent(static fn(CodeWriter $writer) => $writer->addLines($after));
            $writer->line('}');
        } else {
            $writer->addLines($after);
        }

        if ($returning === '*') {
            $this->renderReturningRows($writer, $mapper, $statement, $result);
        } elseif ($returning !== null || $statement->getSelectKey() !== null || $statement->requiresLastInsertId()) {
            $this->renderInsertKey($writer, $mapper, $statement, $args, $result, $provided);
        } elseif ($type === 'void') {
            $writer->line('return;');
        } elseif ($type === 'mixed') {
            $writer->line("return {$result};");
        } elseif ($type === 'bool') {
            $writer->line("return {$result}['rowCount'] > 0;");
        } else {
            $writer->line("return {$result}['rowCount'];");
        }
        return $writer->toString();
    }

    private function renderReturningRows(
        CodeWriter $writer,
        MapperIr $mapper,
        StatementIr $statement,
        string $result,
    ): void {
        $type = $statement->getReturnType();
        $mapId = $statement->getResultMapId();
        $map = $mapId === null ? null : $mapper->getResultMap($mapId);
        $rows = GeneratedNames::localVariable($statement, 'rows');
        $row = GeneratedNames::localVariable($statement, 'row');
        $writer->line("{$rows} = {$result}['rows'];");

        if ($type === 'iterable' || ($map !== null && $type === 'array')) {
            if ($map === null) {
                $writer->line("return {$rows};");
                return;
            }
            $items = GeneratedNames::localVariable($statement, 'items');
            $builder = $this->context->buildMethodName($map);
            $writer->line("{$items} = [];");
            $writer->line("foreach ({$rows} as {$row}) {");
            $writer->line("    {$items}[] = \$this->objectConstructor->{$builder}({$row});");
            $writer->line('}');
            $writer->line("return {$items};");
            return;
        }

        $writer->line("{$row} = {$rows}[0] ?? null;");
        $writer->line("if ({$row} === null) {");
        $writer->line($statement->returnAllowsNull()
            ? '    return null;'
            : "    throw new \\RuntimeException('No rows returned for {$statement->getId()}');");
        $writer->line('}');
        $target = $statement->getAssignToParam();
        if ($map === null) {
            $writer->line("return {$row};");
        } elseif ($target === null) {
            $builder = $this->context->buildMethodName($map);
            $writer->line("return \$this->objectConstructor->{$builder}({$row});");
        } else {
            $hydrator = $this->context->hydrateMethodName($map);
            foreach ($map->getIdProperties() as $property) {
                $writer->addLines($this->context->renderKeyAssignment(
                    $mapper, $statement, $map->getType(), '$' . $target, $property, null, $map
                ));
            }
            $writer->line("\$this->objectConstructor->{$hydrator}(\${$target}, {$row});");
            $writer->line($type === 'void' ? 'return;' : "return \${$target};");
        }
    }

    private function renderInsertKey(
        CodeWriter $writer,
        MapperIr $mapper,
        StatementIr $statement,
        string $args,
        string $result,
        ?string $provided,
    ): void {
        $key = $statement->getSelectKey();
        $value = $provided;
        if ($statement->getReturning() !== null) {
            $row = GeneratedNames::localVariable($statement, 'row');
            $writer->line("{$row} = {$result}['rows'][0] ?? null;");
            $value = $this->renderScalarKey($writer, $statement, "{$row} === null ? null : reset({$row})");
        } elseif ($provided !== null || ($key !== null && $key->getSql() !== '')) {
            // An ignored insert must never pick up a key from an earlier row.
            $writer->line("if ({$result}['rowCount'] === 0) {");
            $writer->line('    ' . $this->missingKeyAction($statement));
            $writer->line('}');
            if ($provided === null) {
                $row = GeneratedNames::localVariable($statement, 'row');
                $query = $this->context->selectKeyMethodName($statement->getId());
                $writer->line("{$row} = \$this->dataAccess->{$query}({$args})[0] ?? null;");
                $value = $this->renderScalarKey($writer, $statement, "{$row} === null ? null : reset({$row})");
            }
        } else {
            $value = $this->renderScalarKey($writer, $statement, "{$result}['lastInsertId']");
        }
        $target = $key?->getKeyParam();
        $property = $key?->getKeyProperty();
        if ($target !== null && $property !== null) {
            $writer->addLines($this->context->renderKeyAssignment(
                $mapper, $statement, $key->getKeyParamType(), '$' . $target, $property, $value
            ));
        }
        $writer->line("return {$value};");
    }

    private function missingKeyAction(StatementIr $statement): string
    {
        return $statement->returnAllowsNull()
            ? 'return null;'
            : "throw new \\RuntimeException('No key returned for {$statement->getId()}');";
    }

    private function renderScalarKey(CodeWriter $writer, StatementIr $statement, string $source): string
    {
        $value = GeneratedNames::localVariable($statement, 'value');
        $writer->line("{$value} = {$source};");
        $writer->line("if ({$value} === null) {");
        $writer->line('    ' . $this->missingKeyAction($statement));
        $writer->line('}');
        $type = $statement->getSelectKey()?->getResultType() ?? $statement->getReturnType();
        if ($type !== 'int' && $type !== 'string') {
            return $value;
        }
        // A scalar SQL result must round-trip, including the driver's zero sentinel.
        // IdentityKey treats integer zero as an unassigned entity ID later in the graph.
        $cast = GeneratedNames::localVariable($statement, 'cast');
        $writer->line("{$cast} = ({$type}){$value};");
        $writer->line("if ((string){$cast} !== (string){$value}) {");
        $writer->line("    throw new \\UnexpectedValueException('Conversion changes identity for {$statement->getId()}');");
        $writer->line('}');
        return $cast;
    }

    /**
     * @return array{0:string[],1:string[]}
     */
    private function renderCollectionCacheSyncMutationParts(StatementIr $statement, MapperIr $mapper): array
    {
        [$ownerSetup, $ownerAction, $ownerCaptureVars, $ownerChanges] = $this->renderCrudCollectionCacheActions(
            $statement,
            $mapper,
            CrudSide::OWNER,
        );
        [$relationSetup, $relationAction, $relationCaptureVars] = $this->renderRelationMutationCollectionCacheActions(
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
            return [[], []];
        }

        $immediate = [...$ownerChanges, ...$targetChanges];
        $captures = array_values(array_unique($captureVars));

        return [
            $setup,
            $this->l2CacheSyncRenderer->renderSyncAction($immediate, $action, $captures, $statement->getClient()),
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
        $prefix = $owner ? '$__colCacheOwner' : '$__colCacheTarget';
        $counter = $owner ? 1500 : 2000;
        foreach ($plans as $plan) {
            $counter++;
            $map = $plan->map;
            $current = $plan->current === null ? null : $this->renderKeyArguments(
                $plan->current, $mapper, $map, $prefix . 'Arg', $counter,
            );
            $old = null;
            $key = '$__targetKey' . $counter;
            $snapshot = '$__targetSnapshot' . $counter;
            $type = $this->context->identityTypeLiteral($map);
            if ($plan->identity !== null) {
                [$parts, $values] = $this->renderKeyArguments($plan->identity, $mapper, $map, '$__targetKeyPart', $counter);
                array_push($setup, ...$parts);
                $setup[] = "{$key} = " . $this->context->renderKeyExpr(array_values($values)) . ';';
                if ($plan->snapshotFields !== null) {
                    $old = $this->l2CacheSyncRenderer->renderSnapshotKey(
                        $plan->snapshotFields, $snapshot, $prefix . 'OldArg', $counter,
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
                $plan->emission, $plan->relationId, $plan->order, $counter, $current, $old, $where, $lookup,
            );
            array_push($setup, ...$prepare);
            array_push($action, ...$evict);
            array_push($captureVars, ...$captures);

            if ($plan->snapshot === SnapshotAction::NONE) {
                continue;
            }
            $remove = "\$this->snapshotStore->remove({$type}, {$key}, \$__cacheTx);";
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
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderRelationMutationCollectionCacheActions(StatementIr $statement, MapperIr $mapper): array
    {
        $plans = $this->writes->relations[$statement->getId()] ?? [];
        $setup = $action = $captureVars = [];
        $normalizedBatchParams = [];
        foreach ($plans as $index => $plan) {
            $counter = $index + 1;
            if ($plan instanceof BatchEvictionPlan) {
                if (!isset($normalizedBatchParams[$plan->batchParam])) {
                    array_push($setup, ...$this->renderIterableParamSnapshotSetup($plan->batchParam, $counter));
                    $normalizedBatchParams[$plan->batchParam] = true;
                }
                [$prepare, $evict, $captures] = $this->renderBatchRelationMutationCollectionCacheAction(
                    $mapper, $plan, $counter,
                );
            } else {
                $prefix = match ($plan->path) {
                    RelationMutationEmissionPath::OWNER_CURRENT => '$__colCacheArg',
                    RelationMutationEmissionPath::TARGET_CURRENT => '$__colCacheTargetArg',
                    RelationMutationEmissionPath::TARGET_LOOKUP => '$__colCacheTargetLookupOldArg',
                };
                $resolved = $this->renderKeyArguments(
                    $plan->arguments, $mapper, $plan->map, $prefix, $counter, $plan->lookup,
                );
                [$prepare, $evict, $captures] = $this->l2CacheSyncRenderer->renderKeyEviction(
                    $plan->relationId, $plan->order, $counter, $resolved,
                );
            }
            array_push($setup, ...$prepare);
            array_push($action, ...$evict);
            array_push($captureVars, ...$captures);
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderBatchRelationMutationCollectionCacheAction(
        MapperIr $mapper,
        BatchEvictionPlan $batchPlan,
        int $counter
    ): array {
        $relationId = $batchPlan->relationId;
        $relationIdLiteral = var_export($relationId, true);
        $targetMap = $batchPlan->map;
        $paramOrder = $batchPlan->order;
        $mutationType = $batchPlan->mutationType;
        $batchParamVar = '$' . $batchPlan->batchParam;
        $itemVar = '$__colCacheBatchItem' . $counter;
        $fallbackVar = '$__colCacheBatchFallback' . $counter;
        $itemHasNullVar = '$__colCacheBatchHasNull' . $counter;
        $keysVar = '$__colCacheBatchKeys' . $counter;
        $oldKeysVar = '$__colCacheBatchOldKeys' . $counter;
        $resolvedKeyVar = '$__colCacheBatchResolvedKey' . $counter;
        $resolvedOldKeyVar = '$__colCacheBatchResolvedOldKey' . $counter;
        $currentResolved = $batchPlan->current === null ? null : $this->renderBatchCurrentKey(
            $batchPlan->current, $mapper, $targetMap, $itemVar, '$__colCacheBatchTargetArg', $counter,
        );
        $lookupResolved = $batchPlan->lookup === null ? null : $this->renderBatchLookupKey(
            $batchPlan->lookup, $mapper, $targetMap, $itemVar, '$__colCacheBatchTargetLookupArg', $counter,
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
                    $paramOrder, $lookupArgVars, $counter + 10000, 4,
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
    private function renderIterableParamSnapshotSetup(string $paramName, int $counter): array
    {
        $paramVar = '$' . $paramName;
        $snapshotVar = '$__colCacheBatchItems' . $counter;
        $sourceVar = '$__colCacheBatchSource' . $counter;

        return [
            "{$snapshotVar} = [];",
            "if (is_iterable({$paramVar})) {",
            "    foreach ({$paramVar} as {$sourceVar}) {",
            "        {$snapshotVar}[] = {$sourceVar};",
            '    }',
            '}',
            "{$paramVar} = {$snapshotVar};",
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
        int $indent = 0
    ): array {
        $pad = str_repeat(' ', $indent);
        $paramsVar = '$__colCacheParams' . $counter;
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
            $expr = $this->renderResultMapObjectReadExpr($mapper, $resultMap, $objectVar, $arg['property'], typeKnown: false);
            $expressions[] = "is_object({$objectVar}) ? ({$expr}) : null";
        }

        return $this->l2CacheSyncRenderer->renderLookupKey($plan, $expressions, $varPrefix, $counter);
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
                KeySourceKind::RESULT_MAP_OBJECT_READ => $this->renderResultMapObjectReadExpr(
                    $mapper, $resultMap, $param, $source['property'],
                ),
                KeySourceKind::WRITE_MAP_OBJECT_READ => $this->renderWriteMapObjectReadExpr($param, $source['property']),
            };
        }
        if ($lookup !== null) {
            return $this->l2CacheSyncRenderer->renderLookupKey($lookup, $expressions, $varPrefix, $counter);
        }

        $setup = $argVars = [];
        foreach ($expressions as $index => $expr) {
            $argVar = $varPrefix . $counter . '_' . $index;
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

            $expr = $this->renderResultMapObjectReadExpr($mapper, $resultMap, $objectVar, $property, typeKnown: false);

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = is_object({$objectVar}) ? ({$expr}) : null;";
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars];
    }

    private function renderResultMapObjectReadExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $objectVar,
        string $property,
        bool $typeKnown = true
    ): string {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $embeddable = $resultMap->findEmbeddable($root)
                ?? throw new \LogicException("Missing planned embeddable '{$root}'");
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId())
                ?? throw new \LogicException("Missing planned embeddable map '{$embeddable->getMapId()}'");

            $rootExpr = $this->context->renderMappedRead($mapper, $resultMap, $objectVar, $root, $typeKnown);
            $tempVar = '$__emb' . $this->embeddableCounter++;
            $childExpr = $this->renderEmbeddableObjectReadExpr($mapper, $embeddableMap, $tempVar, $child, $typeKnown);

            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }

        return $this->context->renderMappedRead($mapper, $resultMap, $objectVar, $property, $typeKnown);
    }

    private function renderEmbeddableObjectReadExpr(
        MapperIr $mapper,
        EmbeddableMapIr $embeddableMap,
        string $objectVar,
        string $property,
        bool $typeKnown
    ): string {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $tempVar = '$__emb' . $this->embeddableCounter++;
            $rootExpr = $this->renderEmbeddableObjectReadExpr($mapper, $embeddableMap, $objectVar, $root, $typeKnown);
            $childExpr = $this->renderEmbeddableObjectReadExpr($mapper, $embeddableMap, $tempVar, $child, $typeKnown);

            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }

        return $this->context->renderMappedRead($mapper, $embeddableMap, $objectVar, $property, $typeKnown);
    }

    private function renderWriteMapObjectReadExpr(string $objectVar, string $property): string
    {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $rootExpr = $this->renderWriteMapObjectReadExpr($objectVar, $root);
            $tempVar = '$__emb' . $this->embeddableCounter++;
            $childExpr = $this->renderWriteMapObjectReadExpr($tempVar, $child);

            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }

        return $this->context->renderReflectionReadExpr($objectVar, $property);
    }
}
