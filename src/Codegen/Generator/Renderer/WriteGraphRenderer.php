<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\GraphArgument;
use Archetype\Codegen\Planning\GraphWriteStep;
use Archetype\Codegen\Planning\MapperReadPlan;
use Archetype\Codegen\Planning\MapperWritePlan;
use Archetype\Codegen\Planning\SnapshotAction;
use Archetype\Codegen\Planning\UpdateFieldPlan;
use Archetype\Codegen\Planning\WriteOperationPlan;

final readonly class WriteGraphRenderer
{
    public function __construct(
        private GeneratorContext $context,
        private MappedStateRenderer $access,
        private L2CacheSyncRenderer $l2CacheSyncRenderer,
        private MapperWritePlan $plan,
        private MapperReadPlan $reads,
    ) {}

    private function state(string ...$parameters): WriteStateRenderer
    {
        return new WriteStateRenderer(
            $this->context, $this->access, $this->plan, $this->l2CacheSyncRenderer, new MethodScope($parameters),
        );
    }

    private function relations(WriteStateRenderer $state): RelationWriteRenderer
    {
        return new RelationWriteRenderer($this->context, $this->access, $this->plan, $state, $this->reads);
    }

    /** @return list<string> */
    public function render(MapperIr $mapper): array
    {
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
                $methods[] = $this->relations($this->state('owner'))->renderOrphanRemovalByOwnerMethod($mapper, $resultMap, $step);
            }
            foreach ($graph->orphanItems[$mapId] ?? [] as $relation) {
                $methods[] = $this->relations($this->state('items'))->renderOrphanRemovalMethod(
                    $mapper, $resultMap, $relation, $mapper->relationTarget($relation),
                );
            }
        }
        if (!$graph->enabled) {
            return $methods;
        }
        $interface = new WriteGraphInterfaceRenderer($this->context, $this->access, $this->plan);
        array_push($methods, ...$interface->render($mapper));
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
        $state = $this->state('entity');
        $relations = $this->relations($state);
        $first = $operation->steps[0];
        $statement = $first->statement;
        $methodName = $this->context->methods($resultMap)->insertGraph;
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $identityKeyLines = $this->access->renderIdentityKeyLines($resultMap, $entityVar);
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $cacheSyncClient = $operation->client;

        $lines = [];
        $generated = $resultMap->getIdStrategy() === ResultMapIr::ID_STRATEGY_GENERATED;
        $captureKey = $operation->capturedKey !== null;
        if ($generated) {
            $property = $resultMap->getIdProperties()[0];
            $read = $state->renderReadExpr($mapper, $resultMap, $entityVar, $property);
            $lines[] = "if (\\Archetype\\Mapper\\IdentityKey::encode({$read}) !== null) {";
            $lines[] = "    throw new \\RuntimeException('Generated id already assigned for {$methodName}');";
            $lines[] = '}';
            $lines[] = "\$this->identityStore->managedForWrite({$identityTypeLiteral}, null, {$entityVar});";
        } else {
            $lines = $state->renderWriteIdentity($mapper, $resultMap, $entityVar);
        }
        $lines = array_merge(
            $lines,
            $relations->renderOwnedRelations($mapper, $resultMap, $owned['insert_before'], StatementIr::KIND_INSERT)
        );

        if (!$generated && $owned['insert_before'] !== []) {
            array_push($lines, ...$state->renderWriteKeyCheck($mapper, $resultMap));
        }
        // A returning row hydrates the object. Other inserts must keep the values
        // bound before a SQL observer could edit them, plus any generated key.
        $hydrate = $statement->getAssignToParam() !== null;
        $snapshot = $this->context->methods($resultMap)->snapshot;
        $captureSnapshot = "\$__writeSnapshot = \$this->{$snapshot}({$entityVar});";
        if (!$hydrate && $identityKeyLines !== []) {
            $lines[] = $captureSnapshot;
        }
        $call = $this->renderStatementCall($state, $mapper, $first, $resultMap, $entityVar, $captureKey ? '$__insertResult' : null);
        $lines = array_merge($lines, $call);

        if ($generated) {
            $source = $captureKey ? '$__insertResult' : $read;
            $lines[] = "if (\\Archetype\\Mapper\\IdentityKey::encode({$source}) === null) {";
            $lines[] = "    throw new \\RuntimeException('Generated id was not assigned for {$methodName}');";
            $lines[] = '}';
            if ($captureKey) {
                array_push($lines, ...$this->access->renderKeyAssignment(
                    $statement, $operation->capturedKey, $entityVar, '$__insertResult',
                ));
            }
        }

        $assigned = $statement->getSelectKey()?->getKeyProperty();
        if ($generated || $hydrate || in_array($assigned, $resultMap->getIdProperties(), true)) {
            array_push($lines, ...$identityKeyLines);
        } else {
            array_push($lines, ...$state->renderWriteKeyCheck($mapper, $resultMap));
        }
        if ($hydrate && $identityKeyLines !== []) {
            $lines[] = $captureSnapshot;
        } elseif ($generated || $assigned !== null) {
            foreach ($plan->properties as $key => $path) {
                if ($path === $assigned || ($generated && in_array($path, $resultMap->getIdProperties(), true))) {
                    $lines[] = '$__writeSnapshot[' . var_export($key, true) . '] = '
                        . $state->renderReadExpr($mapper, $resultMap, $entityVar, $path) . ';';
                }
            }
        }
        foreach (array_slice($operation->steps, 1) as $extra) {
            if ($extra->checkSnapshot) {
                array_push($lines, ...$state->renderNextStatementCheck($resultMap));
            }
            array_push($lines, ...$this->renderStatementCall($state, $mapper, $extra, $resultMap, $entityVar));
            array_push($lines, ...$state->renderWriteKeyCheck($mapper, $resultMap));
        }
        if ($operation->snapshot === SnapshotAction::REPLACE) {
            $lines[] = "if (\$__key !== null) {";
            $lines[] = '    $__tx = ' . $state->transactionExpr($statement->getClient()) . ';';
            foreach ($state->renderStoredIdentity($mapper, $resultMap, $cacheSyncClient, insert: true) as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = "}";
        }

        $lines = array_merge(
            $lines,
            $relations->renderOwnedRelations($mapper, $resultMap, $owned['insert_after'], StatementIr::KIND_INSERT)
        );
        $lines = array_merge(
            $lines,
            $relations->renderLinkInsertRelations($mapper, $resultMap, $entityVar)
        );
        $evictions = $operation->evictions;
        [$prepare, $evict] = $state->renderCollectionEvictions(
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
        $state = $this->state('entity', 'fields');
        $relations = $this->relations($state);
        $plan = $this->plan->operations[$map->getId()]->fields;
        $methodName = $partial
            ? $this->context->methods($map)->updateGraphFields
            : $this->context->methods($map)->updateGraph;
        $entityType = '\\' . ltrim($map->getType(), '\\');
        $params = $partial ? ', array $fields' : '';
        $return = $partial ? 'array' : 'void';
        [$prepare, $replace] = $relations->renderLinkUpdateRelations($mapper, $map, '$entity');
        $lines = [];
        if ($partial) {
            $allowlist = $this->context->methods($map)->updateFieldsAllowlist;
            $lines[] = "if (array_intersect_key(\$fields, \$this->{$allowlist}()) === []) {";
            $lines[] = '    return [];';
            $lines[] = '}';
        }
        if ($plan->statements === [] || $replace !== [] || $owned['update_before'] !== []) {
            array_push($lines, ...$state->renderWriteIdentity($mapper, $map, '$entity'));
        }
        if ($prepare !== []) {
            array_push($lines, ...$prepare, ...$state->renderWriteKeyCheck($mapper, $map));
        }
        if ($owned['update_before'] !== []) {
            array_push($lines, ...$relations->renderOwnedRelations($mapper, $map, $owned['update_before'], StatementIr::KIND_UPDATE));
            array_push($lines, ...$state->renderWriteKeyCheck($mapper, $map));
        }
        if ($partial) {
            $update = $this->context->methods($map)->updateFields;
            $lines[] = "\$written = \$this->{$update}(\$entity, \$fields);";
        } elseif ($plan->statements !== []) {
            $update = $this->context->methods($map)->updateSelf;
            $lines[] = "\$this->{$update}(\$entity);";
        }
        array_push($lines, ...$relations->renderOwnedRelations($mapper, $map, $owned['update_after'], StatementIr::KIND_UPDATE));
        if ($replace !== [] && $owned['update_after'] !== []) {
            array_push($lines, ...$state->renderWriteKeyCheck($mapper, $map));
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
        $methodName = $this->context->methods($resultMap)->supportsUpdateFields;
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
        MapperIr $mapper,
        ResultMapIr $resultMap,
        WriteOperationPlan $operation,
    ): string {
        $state = $this->state('entity');
        $methodName = $this->context->methods($resultMap)->updateSelf;
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $cacheIdentityKeyLines = $state->renderWriteIdentity($mapper, $resultMap, $entityVar, forUpdate: true);
        $cacheSyncClient = $operation->client;
        $evictions = $operation->evictions;
        $lines = [];
        $collectionFieldsVar = null;
        if ($operation->collectionMask !== null) {
            $collectionFieldsVar = '$__collectionFields';
            $lines[] = $collectionFieldsVar . ' = ' . WriteStateRenderer::renderFieldMask($operation->collectionMask) . ';';
        }
        array_push($lines, ...$cacheIdentityKeyLines);
        [$collectionCacheSetup, $collectionCacheAction] = $state->renderCollectionEvictions(
            $mapper, $resultMap, $evictions, $entityVar, $cacheSyncClient, $collectionFieldsVar,
        );
        $lines = array_merge($lines, $collectionCacheSetup);

        foreach ($operation->steps as $step) {
            if ($step->checkSnapshot) {
                array_push($lines, ...$state->renderNextStatementCheck($resultMap));
            }
            $mask = $step->mask !== null ? WriteStateRenderer::renderFieldMask($step->mask) : null;
            array_push($lines, ...$this->renderUpdateStatement($state, $mapper, $resultMap, $step, $mask));
        }
        if ($operation->snapshot === SnapshotAction::REPLACE) {
            $lines = array_merge($lines, $state->renderUpdateCacheSync(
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
        $state = $this->state('entity', 'fields');
        $methodName = $this->context->methods($resultMap)->updateFields;
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $cacheIdentityKeyLines = $state->renderWriteIdentity($mapper, $resultMap, $entityVar, forUpdate: true);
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
        $allowed = WriteStateRenderer::renderFieldMask($plan->allowlist);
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
        [$collectionCacheSetup, $collectionCacheAction] = $state->renderCollectionEvictions(
            $mapper, $resultMap, $evictions, $entityVar, $cacheSyncClient, '$fields',
        );
        $lines = array_merge($lines, $collectionCacheSetup);

        foreach ($operation->steps as $step) {
            if ($step->restrictPartialMask) {
                $lines[] = '$__fields = array_intersect_key($fields, ' . WriteStateRenderer::renderFieldMask($step->mask) . ');';
                $lines[] = 'if ($__fields !== []) {';
            }
            if ($step->checkSnapshot) {
                array_push($lines, ...$state->renderNextStatementCheck($resultMap));
            }
            $mask = $step->restrictPartialMask ? '$__fields' : '$fields';
            array_push($lines, ...$this->renderUpdateStatement($state, $mapper, $resultMap, $step, $mask));
            if ($step->restrictPartialMask) {
                $lines[] = '}';
            }
        }
        if ($operation->partialSnapshot === SnapshotAction::MERGE) {
            $lines = array_merge($lines, $state->renderUpdateCacheSync(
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

    private function renderSnapshot(MapperIr $mapper, ResultMapIr $resultMap, UpdateFieldPlan $plan): string
    {
        $state = $this->state('entity');
        $methodName = $this->context->methods($resultMap)->snapshot;
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';

        $properties = $plan->properties;
        $lines = [];
        // Read-only mappers also need the concrete snapshot, even without WriteGraphMapper.
        foreach (array_unique($resultMap->getDiscriminatorCases()) as $targetId) {
            $target = $mapper->getResultMap($targetId)
                ?? throw new \LogicException("Unknown discriminator resultMap id: {$targetId}");
            $targetType = '\\' . ltrim($target->getType(), '\\');
            $snapshot = $this->context->methods($target)->snapshot;
            $lines[] = "if (\$entity::class === {$targetType}::class) {";
            $lines[] = "    return \$this->{$snapshot}(\$entity);";
            $lines[] = "}";
        }
        if ($properties === []) {
            $lines[] = 'return [];';
        } else {
            $lines[] = 'return [';
            foreach ($properties as $key => $property) {
                $readExpr = $state->renderReadExpr($mapper, $resultMap, $entityVar, $property);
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
        $state = $this->state('entity');
        $relations = $this->relations($state);
        $methodName = $this->context->methods($resultMap)->deleteGraph;
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $identityKeyLines = $state->renderWriteIdentity($mapper, $resultMap, $entityVar);

        $lines = $identityKeyLines;
        foreach ([
            $relations->renderOwnedRelations($mapper, $resultMap, $owned['delete_before'], StatementIr::KIND_DELETE),
            $relations->renderLinkDeleteRelations($mapper, $resultMap, $entityVar),
            $relations->renderDetachRelations($mapper, $resultMap, $entityVar, $owned['detach']),
        ] as $beforeDelete) {
            if ($beforeDelete !== []) {
                $lines = array_merge($lines, $beforeDelete, $state->renderWriteKeyCheck($mapper, $resultMap));
            }
        }
        $client = $operation->client;
        $evictions = $operation->evictions;
        [$collectionCacheSetup, $collectionCacheAction] = $state->renderCollectionEvictions(
            $mapper, $resultMap, $evictions, $entityVar, $client,
        );
        $lines = array_merge($lines, $collectionCacheSetup);
        foreach ($operation->steps as $step) {
            array_push($lines, ...$this->renderStatementCall($state, $mapper, $step, $resultMap, $entityVar));
            array_push($lines, ...$state->renderWriteKeyCheck($mapper, $resultMap));
        }
        if ($operation->snapshot === SnapshotAction::REMOVE) {
            $lines[] = "if (\$__key !== null) {";
            $lines[] = '    $__tx = ' . $state->transactionExpr($client) . ';';
            foreach ($state->renderIdentityEviction($resultMap, $client) as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = "}";
        }
        $lines = array_merge(
            $lines,
            $relations->renderOwnedRelations($mapper, $resultMap, $owned['delete_after'], StatementIr::KIND_DELETE)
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
        WriteStateRenderer $state,
        MapperIr $mapper,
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
            $expressions[$name] = $source === GraphArgument::FIELDS
                ? $mask ?? throw new \LogicException('Missing update field mask')
                : $state->renderReadExpr($mapper, $resultMap, $entityVar, $source);
        }
        $parameters = $this->context->parameters[$step->statement->getId()];
        [$setup, $argsList] = $parameters->graphArguments($state->scope, $variables, $expressions);
        $target = $step->viaMapper ? '$this' : '$this->dataAccess';
        $assign = $result === null ? '' : "{$result} = ";
        return [...$setup, "{$assign}{$target}->{$step->method}({$argsList});"];
    }

    /** @return string[] */
    private function renderUpdateStatement(
        WriteStateRenderer $state,
        MapperIr $mapper,
        ResultMapIr $resultMap,
        GraphWriteStep $step,
        ?string $mask,
    ): array {
        $statement = $step->statement;
        $optimistic = $step->checkRowCount;
        $lines = $this->renderStatementCall(
            $state, $mapper, $step, $resultMap, '$entity', $optimistic ? '$__result' : null, $mask,
        );
        array_push($lines, ...$state->renderWriteKeyCheck($mapper, $resultMap));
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
            $read = $state->renderReadExpr($mapper, $resultMap, '$entity', $version);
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
            $method = GeneratedNames::setter($property, $field?->getSetter());
            return "{$entityVar}->{$method}({$valueExpr});";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey({$entityVar}, {$propExpr}, {$valueExpr});";
    }
}
