<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Planning\GraphArgument;
use Archetype\Codegen\Planning\GraphWriteStep;
use Archetype\Codegen\Planning\MapperWritePlan;
use Archetype\Codegen\Planning\MapWritePlan;
use Archetype\Codegen\Planning\SnapshotAction;
use Archetype\Codegen\Planning\UpdateFieldPlan;
use Archetype\Codegen\Planning\WriteOperationPlan;

final readonly class WriteGraphRenderer
{
    private WritePolicyRenderer $policy;

    public function __construct(
        private GeneratorContext $context,
        private MappedStateRenderer $access,
        private L2CacheSyncRenderer $l2CacheSyncRenderer,
        private MapperWritePlan $plan,
    ) {
        $this->policy = new WritePolicyRenderer($context, $access);
    }

    private function state(string ...$parameters): WriteStateRenderer
    {
        if ($this->plan->graph->contextual) {
            array_push($parameters, 'write', 'collections');
        }
        return new WriteStateRenderer(
            $this->context, $this->access, $this->plan, $this->l2CacheSyncRenderer, new MethodScope($parameters),
        );
    }

    private function relations(WriteStateRenderer $state): RelationWriteRenderer
    {
        return new RelationWriteRenderer($this->context, $this->access, $state, $this->policy);
    }

    /**
     * @param string[] $setup
     * @return string[]
     */
    private function prepareOperation(
        WriteStateRenderer $state,
        ResultMapIr $map,
        WriteOperationPlan $operation,
        array $setup,
    ): array {
        if (!$operation->managesState()) {
            return $setup;
        }
        $publish = $operation->evictions !== [] || ($map->hasCache() && $operation->snapshot !== SnapshotAction::EVICT);
        if ($setup !== [] && array_any($operation->steps, fn(GraphWriteStep $step): bool =>
            $this->context->mapping->dml($step->statementId)->guardBindings
        )) {
            $setup = WriteStateRenderer::guardSetup($state->scope, '$__tx', $setup);
        }
        return [...$state->prepareWrite(self::writer($operation->clients), $publish), ...$setup];
    }

    /** @param non-empty-list<string> $clients */
    private static function writer(array $clients): string
    {
        $executors = array_map(WriteStateRenderer::transactionExpr(...), $clients);
        return count($executors) === 1 ? $executors[0]
            : '\\Archetype\\Database\\TransactionScope::sharedWriter(' . implode(', ', $executors) . ')';
    }

    /** @return list<string> */
    private function checkCascade(ResultMapIr $map, string $kind): array
    {
        $lines = [];
        foreach ($this->plan->preflight[$map->getId()][$kind] ?? [] as $clients) {
            $tx = self::writer($clients);
            $lines[] = "\\Archetype\\Database\\TransactionScope::activeHooks({$tx});";
        }
        return $lines;
    }

    /** @return array{string[], string[]} */
    private function collectionEvictions(
        WriteStateRenderer $state,
        ResultMapIr $map,
        WriteOperationPlan $operation,
        ?string $fields = null,
    ): array {
        if ($operation->evictions === []) {
            return [[], []];
        }
        return $state->collections()->renderGraph($map, $operation, $fields);
    }

    /** @return list<string> */
    public function render(): array
    {
        $graph = $this->plan->graph;
        $methods = [];
        foreach ($this->plan->operations as $mapId => $write) {
            $resultMap = $write->map;
            $plan = $write->fields;
            $owned = $write->relations;
            if ($write->insert !== null) {
                $methods[] = $this->renderInsertGraph($write, $write->insert);
            }
            if ($write->fullUpdateMethod !== null) {
                $methods[] = $this->renderUpdateGraph($resultMap, $write);
            }
            if (isset($graph->partialRelationUpdates[$mapId])) {
                $methods[] = $this->renderUpdateGraph($resultMap, $write, partial: true);
            }
            if ($write->update !== null) {
                $methods[] = $this->renderUpdateSelf($resultMap, $write->update);
                $methods[] = $this->renderUpdateFields($resultMap, $plan, $write->update);
                $methods[] = $this->renderSupportsUpdateFields($resultMap, $write->update);
                $methods[] = $this->renderUpdateFieldsAllowlist($resultMap, $plan);
            }
            $methods[] = $this->renderPersistMissingId($resultMap);
            $methods[] = $this->renderSnapshot($resultMap, $plan);
            if ($write->delete !== null) {
                $methods[] = $this->renderDeleteGraph($write, $write->delete);
            }
            foreach ($owned->orphanOwners as $method => $step) {
                $methods[] = $this->relations($this->state('owner'))->renderOrphanRemovalByOwnerMethod(
                    $resultMap, $method, $step,
                );
            }
            foreach ($owned->orphanItems as $method => $step) {
                $methods[] = $this->relations($this->state('items'))->renderOrphanRemovalMethod($method, $step);
            }
        }
        if (!$graph->enabled) {
            return $methods;
        }
        if ($graph->contextual) {
            $methods[] = $this->policy->validation($this->state(
                'entity', 'operation', 'fields', 'relation', 'items', 'covered', 'cascade', 'type',
            ));
        }
        $interface = new WriteGraphInterfaceRenderer($this->context, $this->access, $this->plan, $this->policy);
        array_push($methods, ...$interface->render());
        return $methods;
    }

    private function renderInsertGraph(MapWritePlan $write, WriteOperationPlan $operation): string
    {
        $resultMap = $write->map;
        $insert = $operation->insertState ?? throw new \LogicException('Missing graph insert plan');
        $state = $this->state('entity');
        $relations = $this->relations($state);
        $first = $operation->steps[0];
        $statement = $this->context->mapping->dml($first->statementId);
        $methodName = $this->context->methods($resultMap)->insertGraph;
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);

        $lines = [];
        $captureKey = $insert->capture !== null;
        if ($insert->generatedProperty !== null) {
            $read = $state->renderReadExpr($resultMap, $entityVar, $insert->generatedProperty);
            $lines[] = "if (\\Archetype\\Mapper\\IdentityKey::encode({$read}) !== null) {";
            $lines[] = "    throw new \\RuntimeException('Generated id already assigned for {$methodName}');";
            $lines[] = '}';
            $lines[] = "\$this->identityStore->managedForWrite({$identityTypeLiteral}, null, {$entityVar});";
        } else {
            $lines = $state->renderWriteIdentity($resultMap, $entityVar);
        }
        $lines = [...$this->policy->enter($resultMap, 'insert'), ...$lines];
        $setup = [
            ...$this->checkCascade($resultMap, 'insert'),
            ...$relations->renderSteps($write, $write->relations->insertBefore),
        ];

        $snapshot = $this->context->methods($resultMap)->snapshot;
        $captureSnapshot = "\$__writeSnapshot = \$this->{$snapshot}({$entityVar});";
        $needsSnapshot = $operation->snapshot === SnapshotAction::REPLACE
            || array_any($operation->steps, static fn(GraphWriteStep $step): bool => $step->checkSnapshot);
        if ($needsSnapshot && !$insert->snapshotAfter) {
            $setup[] = $captureSnapshot;
        }
        array_push($lines, ...$this->prepareOperation($state, $resultMap, $operation, $setup));
        $call = $this->renderStatementCall($state, $first, $resultMap, $entityVar, $captureKey ? '$__insertResult' : null);
        $lines = array_merge($lines, $call);

        if ($insert->generatedProperty !== null) {
            $source = $captureKey ? '$__insertResult' : $read;
            $lines[] = "if (\\Archetype\\Mapper\\IdentityKey::encode({$source}) === null) {";
            $lines[] = "    throw new \\RuntimeException('Generated id was not assigned for {$methodName}');";
            $lines[] = '}';
            if ($captureKey) {
                array_push($lines, ...$this->access->renderKeyAssignment(
                    $state->scope, $statement, $insert->capture, $entityVar, '$__insertResult',
                ));
            }
        }

        if ($insert->readIdentityAfter) {
            array_push($lines, ...$this->access->renderIdentityKeyLines($resultMap, $entityVar, $state->scope));
        } else {
            array_push($lines, ...$state->renderWriteKeyCheck($resultMap));
        }
        if ($needsSnapshot && $insert->snapshotAfter) {
            $lines[] = $captureSnapshot;
        }
        foreach ($needsSnapshot ? $insert->snapshotPatch : [] as $key => $path) {
            $lines[] = '$__writeSnapshot[' . var_export($key, true) . '] = '
                . $state->renderReadExpr($resultMap, $entityVar, $path) . ';';
        }
        array_push($lines, ...$this->policy->synchronize($state, $resultMap, $first));
        foreach (array_slice($operation->steps, 1) as $extra) {
            if ($extra->checkSnapshot) {
                array_push($lines, ...$state->renderNextStatementCheck($resultMap));
            }
            array_push($lines, ...$this->renderStatementCall($state, $extra, $resultMap, $entityVar));
            array_push($lines, ...$this->policy->synchronize($state, $resultMap, $extra));
            array_push($lines, ...$state->renderWriteKeyCheck($resultMap));
        }
        if ($operation->snapshot === SnapshotAction::REPLACE) {
            $lines[] = "if (\$__key !== null) {";
            foreach ($state->renderStoredIdentity($resultMap, $operation->client, insert: true) as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = "}";
        } elseif ($operation->snapshot === SnapshotAction::UNCONFIRMED) {
            $lines[] = '$this->snapshotStore->recordGraphWrite($entity, $__key, []);';
        }

        array_push($lines, ...$relations->renderSteps($write, $write->relations->insertAfter));
        [$prepare, $evict] = $this->collectionEvictions(
            $state, $resultMap, $operation,
        );
        array_push($lines, ...$prepare, ...$evict);

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity{$this->policy->parameter}): void
    {
{$body}
    }
PHP;
    }

    private function renderUpdateGraph(
        ResultMapIr $map,
        MapWritePlan $write,
        bool $partial = false
    ): string {
        $state = $this->state('entity', 'fields');
        $owned = $write->relations;
        $relations = $this->relations($state);
        $methodName = $partial
            ? $this->context->methods($map)->updateGraphFields
            : $this->context->methods($map)->updateGraph;
        $entityType = '\\' . ltrim($map->getType(), '\\');
        $params = $partial ? ', array $fields' : '';
        $return = $partial ? 'array' : 'void';
        $lines = [];
        if ($partial) {
            $allowlist = $this->context->methods($map)->updateFieldsAllowlist;
            $lines[] = "if (array_intersect_key(\$fields, \$this->{$allowlist}()) === []) {";
            $lines[] = '    return [];';
            $lines[] = '}';
        }
        if (isset($this->plan->graph->relationUpdates[$map->getId()])) {
            array_push($lines, ...$this->policy->enter($map, 'update', $partial));
        }
        array_push($lines, ...$this->checkCascade($map, 'update'));
        array_push($lines, ...$relations->renderSteps($write, $owned->updateBefore, $partial));
        if ($partial) {
            $update = $this->context->methods($map)->updateFields;
            $lines[] = "\$written = \$this->{$update}(\$entity, \$fields{$this->policy->argument});";
        } elseif ($write->update !== null) {
            $update = $this->context->methods($map)->updateSelf;
            $lines[] = "\$this->{$update}(\$entity{$this->policy->argument});";
        }
        array_push($lines, ...$relations->renderSteps($write, $owned->updateAfter, $partial));
        if ($partial) {
            $lines[] = 'return $written;';
        }
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity{$params}{$this->policy->parameter}): {$return}
    {
{$body}
    }
PHP;
    }

    private function renderSupportsUpdateFields(ResultMapIr $resultMap, WriteOperationPlan $operation): string
    {
        $methodName = $this->context->methods($resultMap)->supportsUpdateFields;
        $supported = var_export($operation->partialSnapshot !== null, true);

        return <<<PHP
    public function {$methodName}(): bool
    {
        return {$supported};
    }
PHP;
    }

    private function renderUpdateFieldsAllowlist(ResultMapIr $resultMap, UpdateFieldPlan $plan): string
    {
        $methodName = $this->context->methods($resultMap)->updateFieldsAllowlist;
        $body = 'return ' . WriteStateRenderer::renderFieldMask($plan->allowlist) . ';';

        return <<<PHP
    public function {$methodName}(): array
    {
        {$body}
    }
PHP;
    }

    private function renderUpdateSelf(
        ResultMapIr $resultMap,
        WriteOperationPlan $operation,
    ): string {
        $state = $this->state('entity');
        $methodName = $this->context->methods($resultMap)->updateSelf;
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $lines = [
            ...$this->policy->enter($resultMap, 'update', cascade: false),
            WriteStateRenderer::requireLoaded($this->plan->operations[$resultMap->getId()]->fields),
        ];
        $collectionFieldsVar = null;
        if ($operation->collectionMask !== null) {
            $collectionFieldsVar = '$__collectionFields';
            $lines[] = $collectionFieldsVar . ' = ' . WriteStateRenderer::renderFieldMask($operation->collectionMask) . ';';
        }
        array_push($lines, ...$this->updateIdentity($state, $resultMap, $operation));
        [$collectionCacheSetup, $collectionCacheAction] = $this->collectionEvictions(
            $state, $resultMap, $operation, $collectionFieldsVar,
        );
        array_push($lines, ...$this->prepareOperation($state, $resultMap, $operation, $collectionCacheSetup));

        array_push($lines, ...$this->updateSteps($state, $resultMap, $operation));
        $lines = array_merge($lines, $collectionCacheAction);

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity{$this->policy->parameter}): void
    {
{$body}
    }
PHP;
    }

    private function renderUpdateFields(
        ResultMapIr $resultMap,
        UpdateFieldPlan $plan,
        WriteOperationPlan $operation,
    ): string {
        $state = $this->state('entity', 'fields');
        $methodName = $this->context->methods($resultMap)->updateFields;
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');

        if ($operation->partialSnapshot === null) {
            $message = var_export("Partial update requires 'fields' param for {$plan->fullOnlyStatement}.", true);
            return <<<PHP
    public function {$methodName}({$entityType} \$entity, array \$fields{$this->policy->parameter}): array
    {
        throw new \\RuntimeException({$message});
    }
PHP;
        }

        $versionProperty = $operation->partialVersion;
        $allowed = WriteStateRenderer::renderFieldMask($plan->allowlist);
        $lines = [
            "foreach (array_diff_key(\$fields, {$allowed}) as \$__unknown => \$_) {",
            '    unset($fields[$__unknown]);',
            '}',
            'if ($fields === []) {',
            '    return [];',
            '}',
        ];
        array_push($lines, ...$this->policy->enter($resultMap, 'update', partial: true, cascade: false));
        array_push($lines, ...$this->updateIdentity($state, $resultMap, $operation));
        if ($versionProperty !== null) {
            $propExpr = var_export($versionProperty, true);
            $lines[] = "if (!array_key_exists({$propExpr}, \$fields)) {";
            $lines[] = "    \$fields[{$propExpr}] = true;";
            $lines[] = "}";
        }
        [$collectionCacheSetup, $collectionCacheAction] = $this->collectionEvictions(
            $state, $resultMap, $operation, '$fields',
        );
        array_push($lines, ...$this->prepareOperation($state, $resultMap, $operation, $collectionCacheSetup));

        array_push($lines, ...$this->updateSteps($state, $resultMap, $operation, $plan));
        $lines = array_merge($lines, $collectionCacheAction);
        $lines[] = 'return $fields;';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity, array \$fields{$this->policy->parameter}): array
    {
{$body}
    }
PHP;
    }

    private function renderPersistMissingId(ResultMapIr $resultMap): string
    {
        $methodName = $this->context->methods($resultMap)->persistMissingId;
        $mode = $resultMap->getPersistMissingId();
        $modeExpr = var_export($mode, true);

        return <<<PHP
    public function {$methodName}(): string
    {
        return {$modeExpr};
    }
PHP;
    }

    private function renderSnapshot(ResultMapIr $resultMap, UpdateFieldPlan $plan): string
    {
        $state = $this->state('entity');
        $methodName = $this->context->methods($resultMap)->snapshot;
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';

        $properties = $plan->properties;
        $lines = [];
        // Read-only mappers also need the concrete snapshot, even without WriteGraphMapper.
        foreach ($this->context->mapping->objects->discriminators[$resultMap->getId()]->targets ?? [] as $target) {
            $targetType = '\\' . ltrim($target->getType(), '\\');
            $snapshot = $this->context->methods($target)->snapshot;
            $lines[] = "if (\$entity::class === {$targetType}::class) {";
            $lines[] = "    return self::{$snapshot}(\$entity);";
            $lines[] = "}";
        }
        if ($properties === []) {
            $lines[] = 'return [];';
        } else {
            $lines[] = 'return [';
            foreach ($properties as $key => $property) {
                $readExpr = $state->renderReadExpr($resultMap, $entityVar, $property);
                $lines[] = '    ' . var_export($key, true) . ' => ' . $readExpr . ',';
            }
            $lines[] = '];';
        }

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public static function {$methodName}({$entityType} \$entity): array
    {
{$body}
    }
PHP;
    }

    private function renderDeleteGraph(MapWritePlan $write, WriteOperationPlan $operation): string
    {
        $resultMap = $write->map;
        $state = $this->state('entity');
        $relations = $this->relations($state);
        $methodName = $this->context->methods($resultMap)->deleteGraph;
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $lines = [...$this->policy->enter($resultMap, 'delete'), ...$state->renderWriteIdentity($resultMap, $entityVar)];
        [$collectionCacheSetup, $collectionCacheAction] = $this->collectionEvictions(
            $state, $resultMap, $operation,
        );
        array_push($lines, ...$this->prepareOperation($state, $resultMap, $operation, [
            ...$this->checkCascade($resultMap, 'delete'),
            ...$relations->renderSteps($write, $write->relations->deleteBefore),
            ...$collectionCacheSetup,
        ]));
        foreach ($operation->steps as $step) {
            array_push($lines, ...$this->renderStatementCall($state, $step, $resultMap, $entityVar));
            array_push($lines, ...$state->renderWriteKeyCheck($resultMap));
        }
        if ($operation->snapshot === SnapshotAction::EVICT) {
            $lines[] = "if (\$__key !== null) {";
            $lines[] = '    ' . $state->renderIdentityEviction($resultMap);
            $lines[] = "}";
        }
        array_push($lines, ...$relations->renderSteps($write, $write->relations->deleteAfter), ...$collectionCacheAction);

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity{$this->policy->parameter}): void
    {
{$body}
    }
PHP;
    }

    /** @return string[] */
    private function renderStatementCall(
        WriteStateRenderer $state,
        GraphWriteStep $step,
        ResultMapIr $resultMap,
        string $entityVar,
        ?string $result = null,
        ?string $mask = null,
    ): array {
        $variables = $expressions = [];
        foreach ($step->arguments as $name => $source) {
            if ($source === GraphArgument::ENTITY) {
                $variables[$name] = $entityVar;
                continue;
            }
            $expressions[$name] = match ($source) {
                GraphArgument::FIELDS => $mask ?? throw new \LogicException('Missing update field mask'),
                GraphArgument::TENANT, GraphArgument::ACTOR => WritePolicyRenderer::value($source),
                default => $state->renderReadExpr($resultMap, $entityVar, $source),
            };
        }
        $statement = $this->context->mapping->dml($step->statementId);
        $parameters = $this->context->parameters($statement);
        [$setup, $argsList] = $parameters->graphArguments($state->scope, $variables, $expressions);
        $target = $step->viaMapper ? '$this' : '$this->dataAccess';
        $call = "{$target}->{$step->method}";
        $expected = $statement->keyInputs !== [] && (!$step->viaMapper
            || ($statement->helper !== null && isset($this->plan->graphKeys[$statement->id])))
            ? $state->collections()->expectedKeys($statement, $resultMap, $step->arguments) : '';
        if ($statement->singleRow !== null) {
            $argsList .= ', ' . $state->updateArguments($statement->singleRow) . $expected;
            return [...$setup, "\$__affected = {$call}({$argsList})['rowCount'];"];
        }
        $argsList .= $expected;
        if ($step->viaMapper && $statement->confirmGraphRow && $resultMap->getIdProperties() !== []) {
            $scope = $this->context->executionParameters($statement)->scope();
            $argsList .= ', ' . substr($scope->local('__confirmRow'), 1) . ': true';
        }
        $assign = $result === null ? '' : "{$result} = ";
        return [...$setup, "{$assign}{$call}({$argsList});"];
    }

    /** @return list<string> */
    private function updateIdentity(WriteStateRenderer $state, ResultMapIr $map, WriteOperationPlan $operation): array
    {
        return $operation->singleRow !== null
            ? $state->renderManagedIdentity($map, '$entity', remember: true)
            : $state->renderWriteIdentity($map, '$entity', forUpdate: true);
    }

    /** @return string[] */
    private function updateSteps(
        WriteStateRenderer $state,
        ResultMapIr $map,
        WriteOperationPlan $operation,
        ?UpdateFieldPlan $maskPlan = null,
    ): array {
        $partial = $maskPlan !== null;
        $lines = [];
        foreach ($operation->steps as $step) {
            $restrict = $partial && $step->restrictPartialMask;
            $mask = $step->mask === null ? null : WriteStateRenderer::renderFieldMask($step->mask);
            if ($restrict) {
                $lines[] = "\$__fields = array_intersect_key(\$fields, {$mask});";
                $lines[] = 'if ($__fields !== []) {';
            }
            if ($step->checkSnapshot) {
                array_push($lines, ...$state->renderNextStatementCheck($map));
            }
            if ($partial) {
                $mask = $restrict ? '$__fields' : '$fields';
            }
            array_push($lines, ...$this->renderUpdateStatement($state, $map, $step, $mask));
            array_push($lines, ...$this->policy->synchronize($state, $map, $step, $partial));
            if ($restrict) {
                $lines[] = '}';
            }
        }
        // Resolve the written fields only after the last step. A grouped assignment must
        // never enable another branch, even when its target is itself a mask key.
        $groups = $maskPlan->writtenByField ?? [];
        if ($groups !== []) {
            $lines[] = '$__written = array_diff_key($fields, ' . WriteStateRenderer::renderFieldMask($groups) . ');';
            foreach ($groups as $field => $targets) {
                $lines[] = 'if (array_key_exists(' . var_export($field, true) . ', $fields)) {';
                $lines[] = '    $__written += ' . WriteStateRenderer::renderFieldMask($targets) . ';';
                $lines[] = '}';
            }
            $lines[] = '$fields = $__written;';
        }
        return [...$lines, ...$state->renderGraphUpdate($map, $operation, $partial)];
    }

    /** @return string[] */
    private function renderUpdateStatement(
        WriteStateRenderer $state,
        ResultMapIr $resultMap,
        GraphWriteStep $step,
        ?string $mask,
    ): array {
        $optimistic = $step->checkRowCount;
        $confirm = !$step->viaMapper && $step->policy !== null && $resultMap->getIdProperties() !== [];
        $lines = $this->renderStatementCall(
            $state, $step, $resultMap, '$entity', $optimistic || $confirm ? '$__result' : null, $mask,
        );
        $statement = $this->context->mapping->dml($step->statementId);
        if ($statement->singleRow !== null) {
            return $lines;
        }
        array_push($lines, ...$state->renderWriteKeyCheck($resultMap));
        if (!$optimistic && !$confirm) {
            return $lines;
        }

        $suffix = var_export(' in ' . $step->statementId, true);
        $lines[] = '$__count = (int)($__result[\'rowCount\'] ?? 0);';
        if ($optimistic) {
            $lines[] = 'if ($__count === 0) {';
            $lines[] = "    throw new \\Archetype\\Mapper\\OptimisticLockException('Optimistic lock failed for ' . \$entity::class . {$suffix});";
            $lines[] = '}';
        }
        if ($confirm) {
            $lines[] = 'if ($__count !== 1) {';
            $lines[] = "    throw new \\RuntimeException('Expected one row for {$step->statementId}.');";
            $lines[] = '}';
        }

        $assignment = $step->version;
        if ($assignment !== null) {
            $version = $assignment->property;
            $read = $state->renderReadExpr($resultMap, '$entity', $version);
            array_unshift($lines, "\$__version = {$read};");
            $client = var_export($statement->client, true);
            $lines[] = "\$__tx = \$this->dataAccess->transactionExecutor({$client});";
            $lines[] = 'if ($__tx instanceof \Archetype\Database\TransactionHookExecutor && $__tx->getLevel() > 0) {';
            $lines[] = '    $__tx->addAfterRollbackCallback(static function () use ($entity, $__version): void {';
            array_push($lines, ...MappedStateRenderer::renderAssignment(
                $state->scope, $assignment, '$entity', '$__version', '        ',
            ));
            $lines[] = '    });';
            $lines[] = '}';
            array_push($lines, ...MappedStateRenderer::renderAssignment(
                $state->scope, $assignment, '$entity', '$__version + 1',
            ));
            if ($resultMap->getIdProperties() !== []) {
                $lines[] = '$__writeSnapshot[' . var_export($version, true) . '] = ' . $read . ';';
            }
        }
        return $lines;
    }
}
