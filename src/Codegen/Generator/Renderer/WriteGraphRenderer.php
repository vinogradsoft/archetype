<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\Planner\GraphArgument;
use Archetype\Codegen\Generator\Planner\GraphWriteStep;
use Archetype\Codegen\Generator\Planner\MapperReadPlan;
use Archetype\Codegen\Generator\Planner\MapperWritePlan;
use Archetype\Codegen\Generator\Planner\SnapshotAction;
use Archetype\Codegen\Generator\Planner\UpdateFieldPlan;
use Archetype\Codegen\Generator\Planner\WriteGraphPlan;
use Archetype\Codegen\Generator\Planner\WriteOperationPlan;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

final class WriteGraphRenderer
{
    private WriteStateRenderer $state;
    private RelationWriteRenderer $relations;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly L2CacheSyncRenderer $l2CacheSyncRenderer,
        private readonly MapperWritePlan $plan,
        private readonly MapperReadPlan $reads,
    ) {}

    /** @return list<string> */
    public function render(MapperIr $mapper): array
    {
        $this->state = new WriteStateRenderer($this->context, $this->plan, $this->l2CacheSyncRenderer);
        $this->relations = new RelationWriteRenderer($this->context, $this->plan, $this->state, $this->reads);
        $graph = $this->plan->graph;
        $writes = $this->plan->operations;
        $methods = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            $mapId = $resultMap->getId();
            $plan = $writes[$mapId]->fields;
            $owned = $graph->owned[$mapId];
            $write = $writes[$mapId];
            if ($write->insert !== null) {
                $methods[] = $this->renderInsertGraph($mapper, $resultMap, $write->insert, $plan, $owned);
            }
            if ($plan->statements !== [] || isset($graph->relationUpdates[$mapId])) {
                $methods[] = $this->renderUpdateGraph($mapper, $resultMap, $owned);
            }
            if (isset($graph->partialRelationUpdates[$mapId])) {
                $methods[] = $this->renderUpdateGraph($mapper, $resultMap, $owned, partial: true);
            }
            if ($write->update !== null) {
                $methods[] = $this->renderUpdateSelf($mapper, $resultMap, $write->update);
                $methods[] = $this->renderUpdateFields($mapper, $resultMap, $plan, $write->update);
                $methods[] = $this->renderSupportsUpdateFields($resultMap, $plan);
                $methods[] = $this->renderUpdateFieldsAllowlist($resultMap, $plan);
            }
            $methods[] = $this->renderPersistMissingId($resultMap);
            $methods[] = $this->renderSnapshot($mapper, $resultMap, $plan);
            if ($write->delete !== null) {
                $methods[] = $this->renderDeleteGraph($mapper, $resultMap, $write->delete, $owned);
            }
            foreach ($write->relations->orphanOwners as $step) {
                $methods[] = $this->relations->renderOrphanRemovalByOwnerMethod($mapper, $resultMap, $step);
            }
            foreach ($graph->orphanItems[$mapId] ?? [] as $relation) {
                $methods[] = $this->relations->renderOrphanRemovalMethod($mapper, $resultMap, $relation, $mapper->relationTarget($relation));
            }
        }
        if (!$graph->enabled) {
            return $methods;
        }
        $methods[] = $this->renderInterfaceInsertGraph($mapper);
        $methods[] = $this->renderInterfaceUpdateGraph($mapper, $graph);
        $methods[] = $this->renderInterfaceDeleteGraph($mapper);
        $methods[] = $this->renderOrphanDispatch($mapper, $graph->orphanItems, byOwner: false);
        $methods[] = $this->renderOrphanDispatch($mapper, $graph->orphanOwners, byOwner: true);
        $methods[] = $this->renderInterfaceExtractId($mapper);
        $methods[] = $this->renderInterfaceIdentityType($mapper);
        $methods[] = $this->renderInterfacePersistMissingIdPolicy($mapper);
        $methods[] = $this->renderInterfaceSnapshotEntity($mapper);
        $methods[] = $this->renderInterfaceSupportsFieldUpdate($mapper);
        $methods[] = $this->renderInterfaceUpdateFieldsAllowlistUnified($mapper);
        return $methods;
    }

    /**
     * @param array<string, list<RelationMapIr>> $owned
     */
    private function renderInsertGraph(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        WriteOperationPlan $operation,
        UpdateFieldPlan $plan,
        array $owned
    ): string {
        $first = $operation->steps[0];
        $statement = $first->statement;
        $methodName = $this->context->insertGraphMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $identityKeyLines = $this->context->renderIdentityKeyLines($mapper, $resultMap, $entityVar);
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $cacheSyncClient = $operation->client;

        $lines = [];
        $generated = $resultMap->getIdStrategy() === ResultMapIr::ID_STRATEGY_GENERATED;
        $captureKey = false;
        if ($generated) {
            $property = $resultMap->getIdProperties()[0];
            $captureKey = $statement->getSelectKey()?->getKeyProperty() !== $property
                && $statement->getAssignToParam() === null;
            $read = $this->state->renderReadExpr($mapper, $resultMap, $entityVar, $property);
            $lines[] = "if (\\Archetype\\Mapper\\IdentityKey::encode({$read}) !== null) {";
            $lines[] = "    throw new \\RuntimeException('Generated id already assigned for {$methodName}');";
            $lines[] = '}';
            $lines[] = "\$this->identityStore->managedForWrite({$identityTypeLiteral}, null, {$entityVar});";
        } else {
            $lines = $this->state->renderWriteIdentity($mapper, $resultMap, $entityVar);
        }
        $lines = array_merge(
            $lines,
            $this->relations->renderOwnedRelations($mapper, $resultMap, $owned['insert_before'], StatementIr::KIND_INSERT)
        );

        if (!$generated && $owned['insert_before'] !== []) {
            array_push($lines, ...$this->state->renderWriteKeyCheck($mapper, $resultMap));
        }
        // A returning row hydrates the object. Other inserts must keep the values
        // bound before a SQL observer could edit them, plus any generated key.
        $hydrate = $statement->getAssignToParam() !== null;
        $snapshot = $this->context->snapshotMethodName($resultMap);
        $captureSnapshot = "\$__writeSnapshot = \$this->{$snapshot}({$entityVar});";
        if (!$hydrate && $identityKeyLines !== []) {
            $lines[] = $captureSnapshot;
        }
        $call = $this->renderStatementCall($mapper, $first, $resultMap, $entityVar, $captureKey ? '$__insertResult' : null);
        $lines = array_merge($lines, $call);

        if ($generated) {
            $source = $captureKey ? '$__insertResult' : $read;
            $lines[] = "if (\\Archetype\\Mapper\\IdentityKey::encode({$source}) === null) {";
            $lines[] = "    throw new \\RuntimeException('Generated id was not assigned for {$methodName}');";
            $lines[] = '}';
            if ($captureKey) {
                array_push($lines, ...$this->context->renderKeyAssignment(
                    $mapper, $statement, $resultMap->getType(), $entityVar, $property, '$__insertResult', $resultMap
                ));
            }
        }

        $assigned = $statement->getSelectKey()?->getKeyProperty();
        if ($generated || $hydrate || in_array($assigned, $resultMap->getIdProperties(), true)) {
            array_push($lines, ...$identityKeyLines);
        } else {
            array_push($lines, ...$this->state->renderWriteKeyCheck($mapper, $resultMap));
        }
        if ($hydrate && $identityKeyLines !== []) {
            $lines[] = $captureSnapshot;
        } elseif ($generated || $assigned !== null) {
            foreach ($plan->properties as $key => $path) {
                if ($path === $assigned || ($generated && in_array($path, $resultMap->getIdProperties(), true))) {
                    $lines[] = '$__writeSnapshot[' . var_export($key, true) . '] = '
                        . $this->state->renderReadExpr($mapper, $resultMap, $entityVar, $path) . ';';
                }
            }
        }
        foreach (array_slice($operation->steps, 1) as $extra) {
            if ($extra->checkSnapshot) {
                array_push($lines, ...$this->state->renderNextStatementCheck($resultMap));
            }
            array_push($lines, ...$this->renderStatementCall($mapper, $extra, $resultMap, $entityVar));
            array_push($lines, ...$this->state->renderWriteKeyCheck($mapper, $resultMap));
        }
        if ($operation->snapshot === SnapshotAction::REPLACE) {
            $lines[] = "if (\$__key !== null) {";
            $lines[] = '    $__tx = ' . $this->state->transactionExpr($statement->getClient()) . ';';
            foreach ($this->state->renderStoredIdentity($mapper, $resultMap, $cacheSyncClient, insert: true) as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = "}";
        }

        $lines = array_merge(
            $lines,
            $this->relations->renderOwnedRelations($mapper, $resultMap, $owned['insert_after'], StatementIr::KIND_INSERT)
        );
        $lines = array_merge(
            $lines,
            $this->relations->renderLinkInsertRelations($mapper, $resultMap, $entityVar)
        );
        $evictions = $operation->evictions;
        [$prepare, $evict] = $this->state->renderCollectionEvictions(
            $mapper, $resultMap, $evictions, $entityVar, $cacheSyncClient,
        );
        array_push($lines, ...$prepare, ...$evict);

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param array<string, list<RelationMapIr>> $owned
     */
    private function renderUpdateGraph(
        MapperIr $mapper,
        ResultMapIr $map,
        array $owned,
        bool $partial = false
    ): string {
        $plan = $this->plan->operations[$map->getId()]->fields;
        $methodName = $partial
            ? $this->context->updateGraphFieldsMethodName($map)
            : $this->context->updateGraphMethodName($map);
        $entityType = '\\' . ltrim($map->getType(), '\\');
        $params = $partial ? ', array $fields' : '';
        $return = $partial ? 'array' : 'void';
        [$prepare, $replace] = $this->relations->renderLinkUpdateRelations($mapper, $map, '$entity');
        $lines = [];
        if ($partial) {
            $allowlist = $this->context->updateFieldsAllowlistMethodName($map);
            $lines[] = "if (array_intersect_key(\$fields, \$this->{$allowlist}()) === []) {";
            $lines[] = '    return [];';
            $lines[] = '}';
        }
        if ($plan->statements === [] || $replace !== [] || $owned['update_before'] !== []) {
            array_push($lines, ...$this->state->renderWriteIdentity($mapper, $map, '$entity'));
        }
        if ($prepare !== []) {
            array_push($lines, ...$prepare, ...$this->state->renderWriteKeyCheck($mapper, $map));
        }
        if ($owned['update_before'] !== []) {
            array_push($lines, ...$this->relations->renderOwnedRelations($mapper, $map, $owned['update_before'], StatementIr::KIND_UPDATE));
            array_push($lines, ...$this->state->renderWriteKeyCheck($mapper, $map));
        }
        if ($partial) {
            $update = $this->context->updateFieldsMethodName($map);
            $lines[] = "\$written = \$this->{$update}(\$entity, \$fields);";
        } elseif ($plan->statements !== []) {
            $update = $this->context->updateSelfMethodName($map);
            $lines[] = "\$this->{$update}(\$entity);";
        }
        array_push($lines, ...$this->relations->renderOwnedRelations($mapper, $map, $owned['update_after'], StatementIr::KIND_UPDATE));
        if ($replace !== [] && $owned['update_after'] !== []) {
            array_push($lines, ...$this->state->renderWriteKeyCheck($mapper, $map));
        }
        array_push($lines, ...$replace);
        if ($partial) {
            $lines[] = 'return $written;';
        }
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity{$params}): {$return}
    {
{$body}
    }
PHP;
    }

    private function renderSupportsUpdateFields(ResultMapIr $resultMap, UpdateFieldPlan $plan): string
    {
        $methodName = $this->context->supportsUpdateFieldsMethodName($resultMap);
        $supported = $plan->fullOnlyStatement === null ? 'true' : 'false';

        return <<<PHP
    public function {$methodName}(): bool
    {
        return {$supported};
    }
PHP;
    }

    private function renderUpdateFieldsAllowlist(ResultMapIr $resultMap, UpdateFieldPlan $plan): string
    {
        $methodName = $this->context->updateFieldsAllowlistMethodName($resultMap);
        $body = 'return ' . $this->state->renderFieldMask($plan->allowlist) . ';';

        return <<<PHP
    public function {$methodName}(): array
    {
        {$body}
    }
PHP;
    }

    private function renderUpdateSelf(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        WriteOperationPlan $operation,
    ): string {
        $methodName = $this->context->updateSelfMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $cacheIdentityKeyLines = $this->state->renderWriteIdentity($mapper, $resultMap, $entityVar, forUpdate: true);
        $cacheSyncClient = $operation->client;
        $evictions = $operation->evictions;
        $lines = [];
        $collectionFieldsVar = null;
        if ($operation->collectionMask !== null) {
            $collectionFieldsVar = '$__collectionFields';
            $lines[] = $collectionFieldsVar . ' = ' . $this->state->renderFieldMask($operation->collectionMask) . ';';
        }
        array_push($lines, ...$cacheIdentityKeyLines);
        [$collectionCacheSetup, $collectionCacheAction] = $this->state->renderCollectionEvictions(
            $mapper, $resultMap, $evictions, $entityVar, $cacheSyncClient, $collectionFieldsVar,
        );
        $lines = array_merge($lines, $collectionCacheSetup);

        foreach ($operation->steps as $step) {
            if ($step->checkSnapshot) {
                array_push($lines, ...$this->state->renderNextStatementCheck($resultMap));
            }
            $mask = $step->mask !== null ? $this->state->renderFieldMask($step->mask) : null;
            array_push($lines, ...$this->renderUpdateStatement($mapper, $resultMap, $step, $mask));
        }
        if ($operation->snapshot === SnapshotAction::REPLACE) {
            $lines = array_merge($lines, $this->state->renderUpdateCacheSync(
                $mapper, $resultMap, $cacheSyncClient, 'null'
            ));
        }
        $lines = array_merge($lines, $collectionCacheAction);

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderUpdateFields(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        UpdateFieldPlan $plan,
        WriteOperationPlan $operation,
    ): string {
        $methodName = $this->context->updateFieldsMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $cacheIdentityKeyLines = $this->state->renderWriteIdentity($mapper, $resultMap, $entityVar, forUpdate: true);
        $cacheSyncClient = $operation->client;
        $evictions = $operation->evictions;

        if ($operation->partialSnapshot === null) {
            $message = var_export("Partial update requires 'fields' param for {$plan->fullOnlyStatement}.", true);
            return <<<PHP
    public function {$methodName}({$entityType} \$entity, array \$fields): array
    {
        throw new \\RuntimeException({$message});
    }
PHP;
        }

        $versionProperty = $operation->partialVersion;
        $allowed = $this->state->renderFieldMask($plan->allowlist);
        $lines = [
            "foreach (array_diff_key(\$fields, {$allowed}) as \$__unknown => \$_) {",
            '    unset($fields[$__unknown]);',
            '}',
            'if ($fields === []) {',
            '    return [];',
            '}',
        ];
        array_push($lines, ...$cacheIdentityKeyLines);
        if ($versionProperty !== null) {
            $propExpr = var_export($versionProperty, true);
            $lines[] = "if (!array_key_exists({$propExpr}, \$fields)) {";
            $lines[] = "    \$fields[{$propExpr}] = true;";
            $lines[] = "}";
        }
        [$collectionCacheSetup, $collectionCacheAction] = $this->state->renderCollectionEvictions(
            $mapper, $resultMap, $evictions, $entityVar, $cacheSyncClient, '$fields',
        );
        $lines = array_merge($lines, $collectionCacheSetup);

        foreach ($operation->steps as $step) {
            if ($step->restrictPartialMask) {
                $lines[] = '$__fields = array_intersect_key($fields, ' . $this->state->renderFieldMask($step->mask) . ');';
                $lines[] = 'if ($__fields !== []) {';
            }
            if ($step->checkSnapshot) {
                array_push($lines, ...$this->state->renderNextStatementCheck($resultMap));
            }
            $mask = $step->restrictPartialMask ? '$__fields' : '$fields';
            array_push($lines, ...$this->renderUpdateStatement($mapper, $resultMap, $step, $mask));
            if ($step->restrictPartialMask) {
                $lines[] = '}';
            }
        }
        if ($operation->partialSnapshot === SnapshotAction::MERGE) {
            $lines = array_merge($lines, $this->state->renderUpdateCacheSync(
                $mapper, $resultMap, $cacheSyncClient, '$fields'
            ));
        }
        $lines = array_merge($lines, $collectionCacheAction);
        $lines[] = 'return $fields;';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity, array \$fields): array
    {
{$body}
    }
PHP;
    }

    private function renderPersistMissingId(ResultMapIr $resultMap): string
    {
        $methodName = $this->context->persistMissingIdMethodName($resultMap);
        $mode = $resultMap->getPersistMissingId();
        $modeExpr = var_export($mode, true);

        return <<<PHP
    public function {$methodName}(): string
    {
        return {$modeExpr};
    }
PHP;
    }

    private function renderSnapshot(MapperIr $mapper, ResultMapIr $resultMap, UpdateFieldPlan $plan): string
    {
        $methodName = $this->context->snapshotMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';

        $properties = $plan->properties;
        $lines = [];
        // Read-only mappers also need the concrete snapshot, even without WriteGraphMapper.
        foreach (array_unique($resultMap->getDiscriminatorCases()) as $targetId) {
            $target = $mapper->getResultMap($targetId)
                ?? throw new \LogicException("Unknown discriminator resultMap id: {$targetId}");
            $targetType = '\\' . ltrim($target->getType(), '\\');
            $snapshot = $this->context->snapshotMethodName($target);
            $lines[] = "if (\$entity::class === {$targetType}::class) {";
            $lines[] = "    return \$this->{$snapshot}(\$entity);";
            $lines[] = "}";
        }
        if ($properties === []) {
            $lines[] = 'return [];';
        } else {
            $lines[] = 'return [';
            foreach ($properties as $key => $property) {
                $readExpr = $this->state->renderReadExpr($mapper, $resultMap, $entityVar, $property);
                $lines[] = '    ' . var_export($key, true) . ' => ' . $readExpr . ',';
            }
            $lines[] = '];';
        }

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): array
    {
{$body}
    }
PHP;
    }

    /**
     * @param array<string, list<RelationMapIr>> $owned
     */
    private function renderDeleteGraph(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        WriteOperationPlan $operation,
        array $owned,
    ): string {
        $methodName = $this->context->deleteGraphMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $identityKeyLines = $this->state->renderWriteIdentity($mapper, $resultMap, $entityVar);

        $lines = $identityKeyLines;
        foreach ([
            $this->relations->renderOwnedRelations($mapper, $resultMap, $owned['delete_before'], StatementIr::KIND_DELETE),
            $this->relations->renderLinkDeleteRelations($mapper, $resultMap, $entityVar),
            $this->relations->renderDetachRelations($mapper, $resultMap, $entityVar, $owned['detach']),
        ] as $beforeDelete) {
            if ($beforeDelete !== []) {
                $lines = array_merge($lines, $beforeDelete, $this->state->renderWriteKeyCheck($mapper, $resultMap));
            }
        }
        $client = $operation->client;
        $evictions = $operation->evictions;
        [$collectionCacheSetup, $collectionCacheAction] = $this->state->renderCollectionEvictions(
            $mapper, $resultMap, $evictions, $entityVar, $client,
        );
        $lines = array_merge($lines, $collectionCacheSetup);
        foreach ($operation->steps as $step) {
            array_push($lines, ...$this->renderStatementCall($mapper, $step, $resultMap, $entityVar));
            array_push($lines, ...$this->state->renderWriteKeyCheck($mapper, $resultMap));
        }
        if ($operation->snapshot === SnapshotAction::REMOVE) {
            $lines[] = "if (\$__key !== null) {";
            $lines[] = '    $__tx = ' . $this->state->transactionExpr($client) . ';';
            foreach ($this->state->renderIdentityEviction($resultMap, $client) as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = "}";
        }
        $lines = array_merge(
            $lines,
            $this->relations->renderOwnedRelations($mapper, $resultMap, $owned['delete_after'], StatementIr::KIND_DELETE)
        );
        $lines = array_merge($lines, $collectionCacheAction);

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    /** @return string[] */
    private function renderStatementCall(
        MapperIr $mapper,
        GraphWriteStep $step,
        ResultMapIr $resultMap,
        string $entityVar,
        ?string $result = null,
        ?string $mask = null,
    ): array {
        $args = [];
        foreach ($step->arguments as $source) {
            $args[] = match ($source) {
                GraphArgument::ENTITY => $entityVar,
                GraphArgument::FIELDS => $mask ?? throw new \LogicException('Missing update field mask'),
                default => $this->state->renderReadExpr($mapper, $resultMap, $entityVar, $source),
            };
        }
        $argsList = implode(', ', $args);
        $target = $step->viaMapper ? '$this' : '$this->dataAccess';
        $assign = $result === null ? '' : "{$result} = ";
        return ["{$assign}{$target}->{$step->method}({$argsList});"];
    }

    /** @return string[] */
    private function renderUpdateStatement(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        GraphWriteStep $step,
        ?string $mask,
    ): array {
        $statement = $step->statement;
        $optimistic = $step->checkRowCount;
        $lines = $this->renderStatementCall(
            $mapper, $step, $resultMap, '$entity', $optimistic ? '$__result' : null, $mask,
        );
        array_push($lines, ...$this->state->renderWriteKeyCheck($mapper, $resultMap));
        if (!$optimistic) {
            return $lines;
        }

        $suffix = var_export(' in ' . $statement->getId(), true);
        $lines[] = '$__count = (int)($__result[\'rowCount\'] ?? 0);';
        $lines[] = 'if ($__count === 0) {';
        $lines[] = "    throw new \\Archetype\\Mapper\\OptimisticLockException('Optimistic lock failed for ' . \$entity::class . {$suffix});";
        $lines[] = '}';

        $version = $step->versionProperty;
        if ($version !== null) {
            $read = $this->state->renderReadExpr($mapper, $resultMap, '$entity', $version);
            array_unshift($lines, "\$__version = {$read};");
            $client = var_export($statement->getClient(), true);
            $lines[] = "\$__tx = \$this->dataAccess->transactionExecutor({$client});";
            $lines[] = 'if ($__tx instanceof \Archetype\Database\TransactionHookExecutor && $__tx->getLevel() > 0) {';
            $lines[] = '    $__tx->addAfterRollbackCallback(static function () use ($entity, $__version): void {';
            $lines[] = '        ' . $this->renderAssignLine($mapper, $resultMap, '$entity', $version, '$__version');
            $lines[] = '    });';
            $lines[] = '}';
            $lines[] = $this->renderAssignLine($mapper, $resultMap, '$entity', $version, '$__version + 1');
            if ($resultMap->getIdProperties() !== []) {
                $lines[] = '$__writeSnapshot[' . var_export($version, true) . '] = ' . $read . ';';
            }
        }
        return $lines;
    }

    private function renderAssignLine(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $property,
        string $valueExpr
    ): string {
        $field = $resultMap->findField($property);
        $access = $field?->getWriteAccess()
            ?? $resultMap->getWriteAccess()
            ?? $mapper->getWriteAccess();
        if ($access === 'setter') {
            $method = $this->context->setterName($property, $field?->getSetter());
            return "{$entityVar}->{$method}({$valueExpr});";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey({$entityVar}, {$propExpr}, {$valueExpr});";
    }

    private function renderInterfaceInsertGraph(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getInsertIds() === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $this->context->insertGraphMethodName($resultMap);
            $lines[] = "if (\$entity::class === {$entityType}::class) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for insertGraph: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function insertGraph(object \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceUpdateGraph(MapperIr $mapper, WriteGraphPlan $graph): string
    {
        $lines = [];
        $lines[] = 'if ($fields !== null) {';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            if ($resultMap->getUpdateIds() === []) {
                if (isset($graph->relationUpdates[$resultMap->getId()])) {
                    $lines[] = "    if (\$entity::class === {$entityType}::class) {";
                    $lines[] = "        throw new \\RuntimeException('Partial update requires an update statement for ' . \$entity::class);";
                    $lines[] = "    }";
                }
                continue;
            }
            if (isset($graph->partialRelationUpdates[$resultMap->getId()])) {
                $method = $this->context->updateGraphFieldsMethodName($resultMap);
            } else {
                $method = $this->context->updateFieldsMethodName($resultMap);
            }
            $lines[] = "    if (\$entity::class === {$entityType}::class) {";
            $lines[] = "        return \$this->{$method}(\$entity, \$fields);";
            $lines[] = "    }";
        }
        $lines[] = '}';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $hasUpdate = $resultMap->getUpdateIds() !== [];
            $hasOwnedUpdates = isset($graph->relationUpdates[$resultMap->getId()]);
            if (!$hasUpdate && !$hasOwnedUpdates) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $hasOwnedUpdates
                ? $this->context->updateGraphMethodName($resultMap)
                : $this->context->updateSelfMethodName($resultMap);
            $lines[] = "if (\$entity::class === {$entityType}::class) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return null;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for updateGraph: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function updateGraph(object \$entity, ?array \$fields = null): ?array
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceDeleteGraph(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getDeleteIds() === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $this->context->deleteGraphMethodName($resultMap);
            $lines[] = "if (\$entity::class === {$entityType}::class) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for deleteGraph: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function deleteGraph(object \$entity): void
    {
{$body}
    }
PHP;
    }

    /** @param array<string, list<RelationMapIr>> $relations */
    private function renderOrphanDispatch(MapperIr $mapper, array $relations, bool $byOwner): string
    {
        $name = $byOwner ? 'removeOrphansByOwner' : 'removeOrphans';
        $items = $byOwner ? '' : ', iterable $items';
        $argument = $byOwner ? '$owner' : '$items';
        $lines = [];
        foreach ($relations as $id => $collection) {
            $map = $mapper->getResultMap($id) ?? throw new \LogicException("Missing resultMap '{$id}'");
            $owner = '\\' . ltrim($map->getType(), '\\');
            foreach ($collection as $relation) {
                $property = $relation->getProperty();
                $method = $byOwner
                    ? $this->context->orphanRemovalByOwnerMethodName($map, $property)
                    : $this->context->orphanRemovalMethodName($map, $property);
                $prop = var_export($property, true);
                $lines[] = "if (\$owner::class === {$owner}::class && \$relation === {$prop}) {";
                $lines[] = "    \$this->{$method}({$argument});";
                $lines[] = '    return;';
                $lines[] = '}';
            }
        }
        $lines[] = "throw new \\RuntimeException('Unsupported orphan relation: ' . \$owner::class . '::' . \$relation);";
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$name}(object \$owner, string \$relation{$items}): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceExtractId(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $idProperties = $resultMap->getIdProperties();
            if ($idProperties === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $lines[] = '    ' . var_export($entityClass, true) . ' => static function(object $entity): mixed {';
            if (count($idProperties) === 1) {
                $idProperty = $idProperties[0];
                $readExpr = $this->state->renderReadExpr($mapper, $resultMap, '$entity', $idProperty);
                $lines[] = "        return {$readExpr};";
            } else {
                $parts = [];
                foreach ($idProperties as $index => $idProperty) {
                    $var = '$id' . $index;
                    $readExpr = $this->state->renderReadExpr($mapper, $resultMap, '$entity', $idProperty);
                    $lines[] = "        {$var} = {$readExpr};";
                    $lines[] = "        if ({$var} === null || {$var} === '' || {$var} === 0) {";
                        $lines[] = "            return null;";
                    $lines[] = "        }";
                    $parts[] = $var;
                }
                $joined = implode(', ', $parts);
                $lines[] = "        return [{$joined}];";
            }
            $lines[] = '    },';
        }
        $lines[] = '];';
        $lines[] = '$__fn = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__fn === null) {';
        $lines[] = '    return null;';
        $lines[] = '}';
        $lines[] = 'return $__fn($entity);';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function extractId(object \$entity): mixed
    {
{$body}
    }
PHP;
    }

    private function renderInterfacePersistMissingIdPolicy(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $entityClass = ltrim($resultMap->getType(), '\\');
            $method = $this->context->persistMissingIdMethodName($resultMap);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . var_export($method, true) . ',';
        }
        $lines[] = '];';
        $lines[] = '$__method = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__method === null) {';
        $lines[] = "    return 'error';";
        $lines[] = '}';
        $lines[] = 'return $this->{$__method}();';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function persistMissingIdPolicy(object \$entity): string
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceIdentityType(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $entityClass = ltrim($resultMap->getType(), '\\');
            $identityType = $this->context->identityTypeLiteral($resultMap);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $identityType . ',';
        }
        $lines[] = '];';
        $lines[] = '$__type = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__type === null) {';
        $lines[] = "    throw new \\RuntimeException('Unsupported entity for identityType: ' . \$entity::class);";
        $lines[] = '}';
        $lines[] = 'return $__type;';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function identityType(object \$entity): string
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceSnapshotEntity(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $entityClass = ltrim($resultMap->getType(), '\\');
            $method = $this->context->snapshotMethodName($resultMap);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . var_export($method, true) . ',';
        }
        $lines[] = '];';
        $lines[] = '$__method = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__method === null) {';
        $lines[] = "    throw new \\RuntimeException('Unsupported entity for snapshot: ' . \$entity::class);";
        $lines[] = '}';
        $lines[] = 'return $this->{$__method}($entity);';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function snapshotEntity(object \$entity): array
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceSupportsFieldUpdate(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $updateIds = $resultMap->getUpdateIds();
            if ($updateIds === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $supported = $this->plan->operations[$resultMap->getId()]->fields->fullOnlyStatement === null ? 'true' : 'false';
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $supported . ',';
        }
        $lines[] = '];';
        $lines[] = 'return $__map[$entity::class] ?? false;';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function supportsFieldUpdate(object \$entity): bool
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceUpdateFieldsAllowlistUnified(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $updateIds = $resultMap->getUpdateIds();
            if ($updateIds === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $literal = $this->state->renderFieldMask($this->plan->operations[$resultMap->getId()]->fields->allowlist);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $literal . ',';
        }
        $lines[] = '];';
        $lines[] = 'return $__map[$entity::class] ?? null;';

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function updateFieldsAllowlist(object \$entity): ?array
    {
{$body}
    }
PHP;
    }
}
