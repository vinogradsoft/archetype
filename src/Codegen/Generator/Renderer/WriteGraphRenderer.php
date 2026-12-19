<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\Planner\CrudSide;
use Archetype\Codegen\Generator\Planner\GraphArgument;
use Archetype\Codegen\Generator\Planner\GraphWriteStep;
use Archetype\Codegen\Generator\Planner\LookupOldKeyPlan;
use Archetype\Codegen\Generator\Planner\MapWritePlan;
use Archetype\Codegen\Generator\Planner\RelationWriteStep;
use Archetype\Codegen\Generator\Planner\SnapshotAction;
use Archetype\Codegen\Generator\Planner\UpdateFieldPlan;
use Archetype\Codegen\Generator\Planner\WriteGraphEmissionPath;
use Archetype\Codegen\Generator\Planner\WriteGraphEvictionPlan;
use Archetype\Codegen\Generator\Planner\WriteGraphPlan;
use Archetype\Codegen\Generator\Planner\WriteOperationPlan;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/** @phpstan-import-type ResolvedKey from L2CacheSyncRenderer */
final class WriteGraphRenderer
{
    private const int DEFAULT_BATCH_CHUNK = 1000;
    private int $embeddableCounter = 0;
    private WriteGraphPlan $graph;
    /** @var array<string, MapWritePlan> */
    private array $writes;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly L2CacheSyncRenderer $l2CacheSyncRenderer,
    ) {}

    /**
     * @param array<string, MapWritePlan> $writes
     * @return string[]
     */
    public function render(MapperIr $mapper, WriteGraphPlan $graph, array $writes): array
    {
        $this->embeddableCounter = 0;
        $this->graph = $graph;
        $methods = [];
        $this->writes = $writes;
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
                $methods[] = $this->renderOrphanRemovalByOwnerMethod($mapper, $resultMap, $step);
            }
            foreach ($graph->orphanItems[$mapId] ?? [] as $relation) {
                $methods[] = $this->renderOrphanRemovalMethod($mapper, $resultMap, $relation, $mapper->relationTarget($relation));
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

    private function batchChunkSize(RelationMapIr $relation): int
    {
        return $relation->getBatchChunk() ?? self::DEFAULT_BATCH_CHUNK;
    }

    /**
     * @return string[]
     */
    private function renderBatchChunkCall(
        string $itemsVar,
        string $callable,
        int $chunkSize,
        int $counter,
        int $indent = 0
    ): array {
        $pad = str_repeat('    ', $indent);
        $chunkVar = '$__chunk' . $counter;
        $countVar = '$__chunkCount' . $counter;
        $itemVar = '$__chunkItem' . $counter;
        $lines = [];
        $lines[] = "{$pad}if (is_iterable({$itemsVar})) {";
        $lines[] = "{$pad}    {$chunkVar} = [];";
        $lines[] = "{$pad}    {$countVar} = 0;";
        $lines[] = "{$pad}    foreach ({$itemsVar} as {$itemVar}) {";
        $lines[] = "{$pad}        {$chunkVar}[] = {$itemVar};";
        $lines[] = "{$pad}        {$countVar}++;";
        $lines[] = "{$pad}        if ({$countVar} === {$chunkSize}) {";
        $lines[] = "{$pad}            {$callable}({$chunkVar});";
        $lines[] = "{$pad}            {$chunkVar} = [];";
        $lines[] = "{$pad}            {$countVar} = 0;";
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}    if ({$chunkVar} !== []) {";
        $lines[] = "{$pad}        {$callable}({$chunkVar});";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /**
     * @param array<string, true>|null $mask Known assignments for an updateBatch.
     * @return string[]
     */
    private function renderOwnedBatch(
        MapperIr $mapper,
        ResultMapIr $owner,
        RelationMapIr $relation,
        string $items,
        string $id,
        int $counter,
        ?array $mask = null
    ): array {
        $target = $mapper->relationTarget($relation);
        $size = $this->batchChunkSize($relation);
        $method = $this->graph->dmlMethod($id);
        if ($target === null || $target->getIdProperties() === []) {
            return $this->renderBatchChunkCall($items, '$this->' . $method, $size, $counter);
        }
        $statement = $mapper->getStatement($id) ?? throw new \LogicException("Unknown batch statement '{$id}'");
        $client = $statement->getClient();
        $insert = $statement->getKind() === StatementIr::KIND_INSERT;
        $save = $insert || $mask !== null;
        $lines = [
            '$__writeChunk = function (array $__items): void {',
            '    $__prepared = [];',
            '    foreach ($__items as $entity) {',
            ...$this->renderChildGuard($mapper, $owner, $relation, '$entity', '        '),
        ];
        $prepare = $this->renderWriteIdentity($mapper, $target, '$entity', forUpdate: $mask !== null);
        $tuple = '$__key';
        if ($save) {
            if ($insert) {
                $snapshot = $this->context->snapshotMethodName($target);
                $prepare[] = "\$__writeSnapshot = \$this->{$snapshot}(\$entity);";
            }
            $tuple .= ', $entity, $__writeSnapshot';
            if (!$insert) {
                $tuple .= ', $__managed';
            }
            if (count($target->getIdProperties()) === 1) {
                $tuple .= ', $__keyPart0';
            }
        }
        foreach ($prepare as $line) {
            $lines[] = '        ' . $line;
        }
        $lines[] = '        if ($__key === null) {';
        $lines[] = "            throw new \\RuntimeException('Missing child identifier for {$id}');";
        $lines[] = '        }';
        if ($statement->getKind() !== StatementIr::KIND_DELETE) {
            $lines[] = '        if (isset($__prepared[$__key])) {';
            $lines[] = "            throw new \\RuntimeException('Duplicate child identifier for {$id}');";
            $lines[] = '        }';
        }
        $lines[] = "        \$__prepared[\$__key] = [{$tuple}];";
        $lines[] = '    }';
        $lines[] = "    \$this->{$method}(\$__items);";
        $lines[] = '    $__tx = ' . $this->transactionExpr($client) . ';';
        $lines[] = "    foreach (\$__prepared as [{$tuple}]) {";
        $sync = $save
            ? array_merge(
                $this->renderWriteKeyCheck($mapper, $target),
                $this->renderStoredIdentity($mapper, $target, $client, $insert, $mask === null ? 'null' : $this->renderFieldMask($mask))
            )
            : $this->renderIdentityEviction($target, $client);
        foreach ($sync as $line) {
            $lines[] = '        ' . $line;
        }
        $lines[] = '    }';
        $lines[] = '};';
        return array_merge($lines, $this->renderBatchChunkCall($items, '$__writeChunk', $size, $counter));
    }

    /** @return string[] */
    private function renderStoredIdentity(
        MapperIr $mapper,
        ResultMapIr $map,
        ?string $client,
        bool $insert,
        string $mask = 'null'
    ): array {
        $type = $this->context->identityTypeLiteral($map);
        $lines = $insert
            ? ["\$this->identityStore->put({$type}, \$__key, \$entity, \$__tx);"]
            : [
                'if ($__managed !== $entity) {',
                "    \$this->identityStore->remove({$type}, \$__key, \$__tx);",
                '}',
            ];
        $lines[] = "\$this->snapshotStore->put({$type}, \$__key, \$__writeSnapshot, {$mask}, \$__tx, \$entity);";
        if ($map->hasCache()) {
            array_push($lines, ...$this->renderEntityCacheSyncAfterWrite($mapper, $map, '$entity', '$__key', $client));
        }
        return $lines;
    }

    /** @return string[] */
    private function renderIdentityEviction(ResultMapIr $map, ?string $client, ?string $key = '$__key'): array
    {
        $type = $this->context->identityTypeLiteral($map);
        // An owner-only predicate does not expose the affected child IDs.
        $remove = $key === null ? "removeType({$type}, \$__tx)" : "remove({$type}, {$key}, \$__tx)";
        $lines = [
            "\$this->identityStore->{$remove};",
            "\$this->snapshotStore->{$remove};",
        ];
        if ($map->hasCache()) {
            $evict = $key === null
                ? "\$this->l2EntityCacheEvictTypeRegion({$type});"
                : "\$this->l2EntityCacheEvict({$type}, {$key});";
            array_push($lines, ...$this->l2CacheSyncRenderer->renderSyncAction([], [$evict], $key === null ? [] : [$key], $client));
        }
        return $lines;
    }

    /** @return string[] */
    private function renderWriteIdentity(MapperIr $mapper, ResultMapIr $map, string $entity, bool $forUpdate = false): array
    {
        $lines = $this->context->renderIdentityKeyLines($mapper, $map, $entity);
        if ($lines !== []) {
            $type = $this->context->identityTypeLiteral($map);
            $target = $forUpdate ? '$__managed = ' : '';
            $lines[] = "{$target}\$this->identityStore->managedForWrite({$type}, \$__key, {$entity});";
            if ($forUpdate) {
                $snapshot = $this->context->snapshotMethodName($map);
                $lines[] = "\$__writeSnapshot = \$this->{$snapshot}({$entity});";
            }
        }
        return $lines;
    }

    /** @return list<string> */
    private function renderWriteKeyCheck(MapperIr $mapper, ResultMapIr $map): array
    {
        $parts = [];
        foreach ($map->getIdProperties() as $property) {
            $parts[] = $this->context->renderMappedRead($mapper, $map, '$entity', $property);
        }
        if ($parts === []) {
            return [];
        }
        // Re-encode a scalar only when its raw value changed (e.g. int to numeric string).
        $changed = count($parts) === 1
            ? "(\$__currentKey = {$parts[0]}) !== \$__keyPart0 && "
            : '';
        $value = count($parts) === 1 ? '$__currentKey' : '[' . implode(', ', $parts) . ']';
        return [
            "if ({$changed}\$__key !== \\Archetype\\Mapper\\IdentityKey::encode({$value})) {",
            "    throw new \\RuntimeException('Entity identifier changed during write for ' . \$entity::class);",
            '}',
        ];
    }

    /** @return list<string> */
    private function renderNextStatementCheck(ResultMapIr $map): array
    {
        if ($map->getIdProperties() === []) {
            return [];
        }
        $snapshot = $this->context->snapshotMethodName($map);
        return [
            "if (\$__writeSnapshot !== \$this->{$snapshot}(\$entity)) {",
            "    throw new \\RuntimeException('Entity fields changed between write statements for ' . \$entity::class);",
            '}',
        ];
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
            $read = $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
            $lines[] = "if (\\Archetype\\Mapper\\IdentityKey::encode({$read}) !== null) {";
            $lines[] = "    throw new \\RuntimeException('Generated id already assigned for {$methodName}');";
            $lines[] = '}';
            $lines[] = "\$this->identityStore->managedForWrite({$identityTypeLiteral}, null, {$entityVar});";
        } else {
            $lines = $this->renderWriteIdentity($mapper, $resultMap, $entityVar);
        }
        $lines = array_merge(
            $lines,
            $this->renderOwnedRelations($mapper, $resultMap, $owned['insert_before'], StatementIr::KIND_INSERT)
        );

        if (!$generated && $owned['insert_before'] !== []) {
            array_push($lines, ...$this->renderWriteKeyCheck($mapper, $resultMap));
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
            array_push($lines, ...$this->renderWriteKeyCheck($mapper, $resultMap));
        }
        if ($hydrate && $identityKeyLines !== []) {
            $lines[] = $captureSnapshot;
        } elseif ($generated || $assigned !== null) {
            foreach ($plan->properties as $key => $path) {
                if ($path === $assigned || ($generated && in_array($path, $resultMap->getIdProperties(), true))) {
                    $lines[] = '$__writeSnapshot[' . var_export($key, true) . '] = '
                        . $this->renderReadExpr($mapper, $resultMap, $entityVar, $path) . ';';
                }
            }
        }
        foreach (array_slice($operation->steps, 1) as $extra) {
            if ($extra->checkSnapshot) {
                array_push($lines, ...$this->renderNextStatementCheck($resultMap));
            }
            array_push($lines, ...$this->renderStatementCall($mapper, $extra, $resultMap, $entityVar));
            array_push($lines, ...$this->renderWriteKeyCheck($mapper, $resultMap));
        }
        if ($operation->snapshot === SnapshotAction::REPLACE) {
            $lines[] = "if (\$__key !== null) {";
            $lines[] = '    $__tx = ' . $this->transactionExpr($statement->getClient()) . ';';
            foreach ($this->renderStoredIdentity($mapper, $resultMap, $cacheSyncClient, insert: true) as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = "}";
        }

        $lines = array_merge(
            $lines,
            $this->renderOwnedRelations($mapper, $resultMap, $owned['insert_after'], StatementIr::KIND_INSERT)
        );
        $lines = array_merge(
            $lines,
            $this->renderLinkInsertRelations($mapper, $resultMap, $entityVar)
        );
        $evictions = $operation->evictions;
        [$prepare, $evict] = $this->renderCollectionEvictions(
            $mapper, $resultMap, $evictions, $entityVar, $cacheSyncClient,
        );
        array_push($lines, ...$prepare, ...$evict);

        $body = CodeWriter::fromLines($lines);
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
        $plan = $this->writes[$map->getId()]->fields;
        $methodName = $partial
            ? $this->context->updateGraphFieldsMethodName($map)
            : $this->context->updateGraphMethodName($map);
        $entityType = '\\' . ltrim($map->getType(), '\\');
        $params = $partial ? ', array $fields' : '';
        $return = $partial ? 'array' : 'void';
        [$prepare, $replace] = $this->renderLinkUpdateRelations($mapper, $map, '$entity');
        $lines = [];
        if ($partial) {
            $allowlist = $this->context->updateFieldsAllowlistMethodName($map);
            $lines[] = "if (array_intersect_key(\$fields, \$this->{$allowlist}()) === []) {";
            $lines[] = '    return [];';
            $lines[] = '}';
        }
        if ($plan->statements === [] || $replace !== [] || $owned['update_before'] !== []) {
            array_push($lines, ...$this->renderWriteIdentity($mapper, $map, '$entity'));
        }
        if ($prepare !== []) {
            array_push($lines, ...$prepare, ...$this->renderWriteKeyCheck($mapper, $map));
        }
        if ($owned['update_before'] !== []) {
            array_push($lines, ...$this->renderOwnedRelations($mapper, $map, $owned['update_before'], StatementIr::KIND_UPDATE));
            array_push($lines, ...$this->renderWriteKeyCheck($mapper, $map));
        }
        if ($partial) {
            $update = $this->context->updateFieldsMethodName($map);
            $lines[] = "\$written = \$this->{$update}(\$entity, \$fields);";
        } elseif ($plan->statements !== []) {
            $update = $this->context->updateSelfMethodName($map);
            $lines[] = "\$this->{$update}(\$entity);";
        }
        array_push($lines, ...$this->renderOwnedRelations($mapper, $map, $owned['update_after'], StatementIr::KIND_UPDATE));
        if ($replace !== [] && $owned['update_after'] !== []) {
            array_push($lines, ...$this->renderWriteKeyCheck($mapper, $map));
        }
        array_push($lines, ...$replace);
        if ($partial) {
            $lines[] = 'return $written;';
        }
        $body = CodeWriter::fromLines($lines);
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
        $body = 'return ' . $this->renderFieldMask($plan->allowlist) . ';';

        return <<<PHP
    public function {$methodName}(): array
    {
        {$body}
    }
PHP;
    }

    /** @param array<string, true> $fields */
    private function renderFieldMask(array $fields): string
    {
        $items = [];
        foreach ($fields as $field => $_) {
            $items[] = var_export($field, true) . ' => true';
        }
        return '[' . implode(', ', $items) . ']';
    }

    private function renderUpdateSelf(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        WriteOperationPlan $operation,
    ): string {
        $methodName = $this->context->updateSelfMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $cacheIdentityKeyLines = $this->renderWriteIdentity($mapper, $resultMap, $entityVar, forUpdate: true);
        $cacheSyncClient = $operation->client;
        $evictions = $operation->evictions;
        $lines = [];
        $collectionFieldsVar = null;
        if ($operation->collectionMask !== null) {
            $collectionFieldsVar = '$__collectionFields';
            $lines[] = $collectionFieldsVar . ' = ' . $this->renderFieldMask($operation->collectionMask) . ';';
        }
        array_push($lines, ...$cacheIdentityKeyLines);
        [$collectionCacheSetup, $collectionCacheAction] = $this->renderCollectionEvictions(
            $mapper, $resultMap, $evictions, $entityVar, $cacheSyncClient, $collectionFieldsVar,
        );
        $lines = array_merge($lines, $collectionCacheSetup);

        foreach ($operation->steps as $step) {
            if ($step->checkSnapshot) {
                array_push($lines, ...$this->renderNextStatementCheck($resultMap));
            }
            $mask = $step->mask !== null ? $this->renderFieldMask($step->mask) : null;
            array_push($lines, ...$this->renderUpdateStatement($mapper, $resultMap, $step, $mask));
        }
        if ($operation->snapshot === SnapshotAction::REPLACE) {
            $lines = array_merge($lines, $this->renderUpdateCacheSync(
                $mapper, $resultMap, $cacheSyncClient, 'null'
            ));
        }
        $lines = array_merge($lines, $collectionCacheAction);

        $body = CodeWriter::fromLines($lines);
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
        $cacheIdentityKeyLines = $this->renderWriteIdentity($mapper, $resultMap, $entityVar, forUpdate: true);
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
        $allowed = $this->renderFieldMask($plan->allowlist);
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
        [$collectionCacheSetup, $collectionCacheAction] = $this->renderCollectionEvictions(
            $mapper, $resultMap, $evictions, $entityVar, $cacheSyncClient, '$fields',
        );
        $lines = array_merge($lines, $collectionCacheSetup);

        foreach ($operation->steps as $step) {
            if ($step->restrictPartialMask) {
                $lines[] = '$__fields = array_intersect_key($fields, ' . $this->renderFieldMask($step->mask) . ');';
                $lines[] = 'if ($__fields !== []) {';
            }
            if ($step->checkSnapshot) {
                array_push($lines, ...$this->renderNextStatementCheck($resultMap));
            }
            $mask = $step->restrictPartialMask ? '$__fields' : '$fields';
            array_push($lines, ...$this->renderUpdateStatement($mapper, $resultMap, $step, $mask));
            if ($step->restrictPartialMask) {
                $lines[] = '}';
            }
        }
        if ($operation->partialSnapshot === SnapshotAction::MERGE) {
            $lines = array_merge($lines, $this->renderUpdateCacheSync(
                $mapper, $resultMap, $cacheSyncClient, '$fields'
            ));
        }
        $lines = array_merge($lines, $collectionCacheAction);
        $lines[] = 'return $fields;';

        $body = CodeWriter::fromLines($lines);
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
                $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
                $lines[] = '    ' . var_export($key, true) . ' => ' . $readExpr . ',';
            }
            $lines[] = '];';
        }

        $body = CodeWriter::fromLines($lines);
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
        $identityKeyLines = $this->renderWriteIdentity($mapper, $resultMap, $entityVar);

        $lines = $identityKeyLines;
        foreach ([
            $this->renderOwnedRelations($mapper, $resultMap, $owned['delete_before'], StatementIr::KIND_DELETE),
            $this->renderLinkDeleteRelations($mapper, $resultMap, $entityVar),
            $this->renderDetachRelations($mapper, $resultMap, $entityVar, $owned['detach']),
        ] as $beforeDelete) {
            if ($beforeDelete !== []) {
                $lines = array_merge($lines, $beforeDelete, $this->renderWriteKeyCheck($mapper, $resultMap));
            }
        }
        $client = $operation->client;
        $evictions = $operation->evictions;
        [$collectionCacheSetup, $collectionCacheAction] = $this->renderCollectionEvictions(
            $mapper, $resultMap, $evictions, $entityVar, $client,
        );
        $lines = array_merge($lines, $collectionCacheSetup);
        foreach ($operation->steps as $step) {
            array_push($lines, ...$this->renderStatementCall($mapper, $step, $resultMap, $entityVar));
            array_push($lines, ...$this->renderWriteKeyCheck($mapper, $resultMap));
        }
        if ($operation->snapshot === SnapshotAction::REMOVE) {
            $lines[] = "if (\$__key !== null) {";
            $lines[] = '    $__tx = ' . $this->transactionExpr($client) . ';';
            foreach ($this->renderIdentityEviction($resultMap, $client) as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = "}";
        }
        $lines = array_merge(
            $lines,
            $this->renderOwnedRelations($mapper, $resultMap, $owned['delete_after'], StatementIr::KIND_DELETE)
        );
        $lines = array_merge($lines, $collectionCacheAction);

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderOrphanRemovalMethod(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation,
        ?ResultMapIr $targetMap
    ): string {
        $methodName = $this->context->orphanRemovalMethodName($ownerMap, $relation->getProperty());
        $deleteBatchId = $relation->getDeleteBatchId();

        $lines = [];
        if ($deleteBatchId !== null) {
            $lines = array_merge(
                $lines,
                $this->renderOwnedBatch($mapper, $ownerMap, $relation, '$items', $deleteBatchId, 1)
            );
        } else {
            if ($targetMap === null) {
                throw new \RuntimeException(
                    "Orphan removal for '{$relation->getProperty()}' requires delete or deleteBatch"
                );
            }
            $lines[] = "foreach (\$items as \$item) {";
            $lines[] = "    if (\$item === null) {";
            $lines[] = "        continue;";
            $lines[] = "    }";
            array_push($lines, ...$this->renderChildWrite(
                $mapper, $ownerMap, $relation, $targetMap, StatementIr::KIND_DELETE, '$item', '    '
            ));
            $lines[] = "}";
        }

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}(iterable \$items): void
    {
{$body}
    }
PHP;
    }

    private function renderOrphanRemovalByOwnerMethod(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationWriteStep $step,
    ): string {
        $relation = $step->relation;
        $methodName = $this->context->orphanRemovalByOwnerMethodName($ownerMap, $relation->getProperty());
        $ownerType = '\\' . ltrim($ownerMap->getType(), '\\');
        $ownerVar = '$owner';

        $lines = array_merge(
            $this->renderWriteIdentity($mapper, $ownerMap, $ownerVar),
            $this->renderRelationStatementCall($mapper, $step, $ownerMap, $ownerVar)
        );
        $target = $mapper->relationTarget($relation);
        if ($target !== null && $target->getIdProperties() !== []) {
            $client = $step->statement->getClient();
            $lines[] = '$__tx = ' . $this->transactionExpr($client) . ';';
            array_push($lines, ...$this->renderIdentityEviction($target, $client, null));
        }
        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$ownerType} \$owner): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param list<RelationMapIr> $relations
     * @return string[]
     */
    private function renderOwnedRelations(
        MapperIr $mapper,
        ResultMapIr $owner,
        array $relations,
        string $kind,
    ): array {
        $lines = [];
        foreach ($relations as $index => $relation) {
            $target = $mapper->relationTarget($relation)
                ?? throw new \LogicException("Missing target for owned relation '{$relation->getProperty()}'");
            $counter = $index + 1;
            $relVar = '$__rel' . $counter;
            $read = $this->renderReadExpr($mapper, $owner, '$entity', $relation->getProperty());
            $lines[] = "{$relVar} = {$read};";
            $batch = match ($kind) {
                StatementIr::KIND_INSERT => $relation->getInsertBatchId(),
                StatementIr::KIND_UPDATE => $relation->getUpdateBatchId(),
                StatementIr::KIND_DELETE => $relation->getDeleteBatchId(),
                default => throw new \LogicException("Unknown owned write '{$kind}'"),
            };
            if ($batch !== null) {
                $mask = $kind === StatementIr::KIND_UPDATE
                    ? $this->writes[$owner->getId()]->relations->updateMasks[$relation->getProperty()] : null;
                array_push($lines, ...$this->renderOwnedBatch($mapper, $owner, $relation, $relVar, $batch, $counter, $mask));
                continue;
            }
            if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "if ({$relVar} !== null) {";
                array_push($lines, ...$this->renderChildWrite($mapper, $owner, $relation, $target, $kind, $relVar, '    '));
                $lines[] = '}';
                continue;
            }
            $itemVar = '$__item' . $counter;
            $lines[] = "if (is_iterable({$relVar})) {";
            $lines[] = "    foreach ({$relVar} as {$itemVar}) {";
            $lines[] = "        if ({$itemVar} === null) {";
            $lines[] = '            continue;';
            $lines[] = '        }';
            array_push($lines, ...$this->renderChildWrite($mapper, $owner, $relation, $target, $kind, $itemVar, '        '));
            $lines[] = '    }';
            $lines[] = '}';
        }
        return $lines;
    }

    /** @return list<string> */
    private function renderChildGuard(
        MapperIr $mapper,
        ResultMapIr $owner,
        RelationMapIr $relation,
        string $child,
        string $pad = ''
    ): array {
        $types = [];
        foreach ($mapper->relationTargets($relation) as $map) {
            $types[] = '\\' . ltrim($map->getType(), '\\') . '::class';
        }
        $invalid = count($types) === 1
            ? "{$child}::class !== {$types[0]}"
            : "!in_array({$child}::class, [" . implode(', ', $types) . '], true)';
        $lines = [];
        $branch = 'if';
        if ($relation->isLazy() && $relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
            $proxy = '\\' . $this->context->lazyClassName($owner->getType(), $relation->getProperty());
            $lines[] = "{$pad}if ({$child} instanceof {$proxy}) {";
            $lines[] = "{$pad}    {$child}->__lazyLoad();";
            $branch = '} elseif';
        }
        $lines[] = "{$pad}{$branch} (!is_object({$child}) || {$invalid}) {";
        $lines[] = "{$pad}    throw new \\UnexpectedValueException('Invalid child for {$relation->getProperty()}');";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return list<string> */
    private function renderChildWrite(
        MapperIr $mapper,
        ResultMapIr $owner,
        RelationMapIr $relation,
        ResultMapIr $target,
        string $kind,
        string $child,
        string $pad
    ): array {
        $lines = $this->renderChildGuard($mapper, $owner, $relation, $child, $pad);
        if ($target->hasDiscriminator()) {
            $lines[] = "{$pad}\$this->{$kind}Graph({$child});";
            return $lines;
        }
        $method = match ($kind) {
            StatementIr::KIND_INSERT => $this->context->insertGraphMethodName($target),
            StatementIr::KIND_UPDATE => $this->context->updateGraphMethodName($target),
            StatementIr::KIND_DELETE => $this->context->deleteGraphMethodName($target),
            default => throw new \LogicException("Unknown owned write '{$kind}'"),
        };
        $lines[] = "{$pad}\$this->{$method}({$child});";
        return $lines;
    }

    /**
     * @param RelationMapIr[] $relations
     * @return string[]
     */
    private function renderDetachRelations(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        array $relations
    ): array
    {
        $lines = [];
        foreach ($relations as $index => $relation) {
            $counter = $index + 1;
            $batch = $relation->getDetachBatchId();
            if ($batch !== null) {
                $relVar = '$__rel' . $counter;
                $lines[] = $relVar . ' = ' . $this->renderReadExpr($mapper, $resultMap, $entityVar, $relation->getProperty()) . ';';
                array_push($lines, ...$this->renderOwnedBatch($mapper, $resultMap, $relation, $relVar, $batch, $counter));
            } elseif (isset($this->writes[$resultMap->getId()]->relations->detach[$relation->getProperty()])) {
                $step = $this->writes[$resultMap->getId()]->relations->detach[$relation->getProperty()];
                array_push($lines, ...$this->renderRelationStatementLoop(
                    $mapper, $resultMap, $step, $entityVar, $counter, 'detach',
                ));
            }
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderLinkInsertRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        foreach ($this->writes[$resultMap->getId()]->relations->links as $index => ['link' => $step]) {
            array_push($lines, ...$this->renderRelationStatementLoop(
                $mapper, $resultMap, $step, $entityVar, $index + 1, 'link',
            ));
        }
        return $lines;
    }

    /**
     * Read every replacement before the first write. A lazy collection or an iterator
     * can read the very rows that unlinkByOwner is about to delete.
     * @return array{list<string>, list<string>}
     */
    private function renderLinkUpdateRelations(MapperIr $mapper, ResultMapIr $map, string $owner): array
    {
        $prepare = $writes = [];
        foreach ($this->writes[$map->getId()]->relations->links as $index => ['link' => $link, 'unlinkByOwner' => $unlink]) {
            $counter = $index + 1;
            $relation = $link->relation;
            $target = $link->target;
            $input = null;
            if ($unlink !== null) {
                if ($target !== null && $link->needsChild) {
                    $input = '$__links' . $counter;
                    $read = $this->renderReadExpr($mapper, $map, $owner, $relation->getProperty());
                    array_push($prepare, ...$this->renderReplacementInput($mapper, $map, $relation, $target, $read, $input));
                }
                array_push($writes, ...$this->renderRelationStatementCall($mapper, $unlink, $map, $owner));
                array_push($writes, ...$this->renderWriteKeyCheck($mapper, $map));
            }
            array_push($writes, ...$this->renderRelationStatementLoop(
                $mapper, $map, $link, $owner, $counter, 'link', $input
            ));
        }
        return [$prepare, $writes];
    }

    /** @return list<string> */
    private function renderReplacementInput(
        MapperIr $mapper,
        ResultMapIr $owner,
        RelationMapIr $relation,
        ResultMapIr $target,
        string $read,
        string $input
    ): array {
        $collection = $relation->getKind() === RelationMapIr::KIND_COLLECTION;
        $property = $relation->getProperty();
        $lines = ["{$input} = [];"];
        if ($collection) {
            $lines[] = "\$__source = {$read};";
            $lines[] = 'if (!is_iterable($__source)) {';
            $lines[] = "    throw new \\UnexpectedValueException('Expected an iterable for link collection {$property}');";
            $lines[] = '}';
            $lines[] = 'foreach ($__source as $__child) {';
        } else {
            $lines[] = "if ((\$__child = {$read}) !== null) {";
        }
        foreach ($this->renderRelationTarget($mapper, $owner, $relation, $target, '$__child') as $line) {
            $lines[] = '    ' . $line;
        }
        $keyed = $target->getIdProperties() !== [];
        $lines[] = "    {$input}[] = " . ($keyed ? '[$__child, $__childKey];' : '$__child;');
        $lines[] = '}';
        if ($collection && $keyed) {
            // A generator can mutate an earlier object while advancing to the next item.
            $lines[] = "foreach ({$input} as [\$__child, \$__childKey]) {";
            foreach ($this->renderRelationKeyCheck($mapper, $target, '$__child') as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = '}';
        }
        return $lines;
    }

    private function relationKeyExpr(MapperIr $mapper, ResultMapIr $map, string $child): string
    {
        $parts = [];
        foreach ($map->getIdProperties() as $id) {
            $parts[] = $this->context->renderMappedRead($mapper, $map, $child, $id);
        }
        $value = count($parts) === 1 ? $parts[0] : '[' . implode(', ', $parts) . ']';
        return "\\Archetype\\Mapper\\IdentityKey::encode({$value})";
    }

    /** @return list<string> */
    private function renderRelationTarget(
        MapperIr $mapper,
        ResultMapIr $owner,
        RelationMapIr $relation,
        ResultMapIr $target,
        string $child
    ): array {
        $lines = $this->renderChildGuard($mapper, $owner, $relation, $child);
        $property = $relation->getProperty();
        if ($target->getIdProperties() !== []) {
            $identity = $this->context->identityTypeLiteral($target);
            $lines[] = '$__childKey = ' . $this->relationKeyExpr($mapper, $target, $child) . ';';
            $lines[] = 'if ($__childKey === null) {';
            $lines[] = "    throw new \\UnexpectedValueException('Missing relation target identifier for {$property}');";
            $lines[] = '}';
            $lines[] = "\$this->identityStore->managedForWrite({$identity}, \$__childKey, {$child});";
        }
        return $lines;
    }

    /** @return list<string> */
    private function renderRelationKeyCheck(MapperIr $mapper, ResultMapIr $target, string $child): array
    {
        $key = $this->relationKeyExpr($mapper, $target, $child);
        return [
            "if (\$__childKey !== {$key}) {",
            "    throw new \\RuntimeException('Relation target identifier changed during write for ' . {$child}::class);",
            '}',
        ];
    }

    /**
     * @return string[]
     */
    private function renderLinkDeleteRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        $counter = 0;
        foreach ($this->writes[$resultMap->getId()]->relations->links as ['unlinkByOwner' => $byOwner, 'unlink' => $unlink]) {
            if ($byOwner !== null) {
                array_push($lines, ...$this->renderRelationStatementCall($mapper, $byOwner, $resultMap, $entityVar));
            } elseif ($unlink !== null) {
                array_push($lines, ...$this->renderRelationStatementLoop(
                    $mapper, $resultMap, $unlink, $entityVar, ++$counter, 'unlink',
                ));
            }
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderRelationStatementLoop(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationWriteStep $step,
        string $ownerVar,
        int $counter,
        string $label,
        ?string $input = null
    ): array {
        $relation = $step->relation;
        $target = $step->target;
        $detach = $label === 'detach' && $target !== null && $target->getIdProperties() !== [];
        $client = $step->statement->getClient();
        if (!$step->needsChild) {
            $lines = $this->renderRelationStatementCall($mapper, $step, $ownerMap, $ownerVar);
            if ($detach) {
                $lines[] = '$__tx = ' . $this->transactionExpr($client) . ';';
                array_push($lines, ...$this->renderIdentityEviction($target, $client, null));
            }
            return $lines;
        }
        if ($target === null) {
            throw new \LogicException('Missing target for a planned relation argument');
        }
        $relVar = '$__rel' . $counter;
        $single = $input === null && $relation->getKind() === RelationMapIr::KIND_ASSOCIATION;
        $childVar = $single ? $relVar : '$__item' . $counter;
        [$lines, $args] = $this->renderRelationArguments($mapper, $step, $ownerMap, $ownerVar, $childVar, $counter);
        $argsList = implode(', ', $args);
        $method = $step->method;
        $call = [];
        if ($input !== null) {
            $item = $childVar;
            if ($target->getIdProperties() !== []) {
                $item = "[{$childVar}, \$__childKey]";
                $call = $this->renderRelationKeyCheck($mapper, $target, $childVar);
            }
            $lines[] = "foreach ({$input} as {$item}) {";
        } else {
            $call = $this->renderRelationTarget($mapper, $ownerMap, $relation, $target, $childVar);
            $lines[] = $relVar . ' = ' . $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $relation->getProperty()) . ';';
            if ($single) {
                $lines[] = "if ({$relVar} !== null) {";
            } else {
                $lines[] = "if (is_iterable({$relVar})) {";
                $lines[] = "    foreach ({$relVar} as {$childVar}) {";
                $lines[] = "        if ({$childVar} === null) {";
                $lines[] = '            continue;';
                $lines[] = '        }';
            }
        }
        $call[] = "\$this->{$method}({$argsList});";
        if ($detach) {
            $call[] = '$__tx = ' . $this->transactionExpr($client) . ';';
            array_push($call, ...$this->renderIdentityEviction($target, $client, '$__childKey'));
        }
        array_push($call, ...$this->renderWriteKeyCheck($mapper, $ownerMap));
        $nested = !$single && $input === null;
        $pad = $nested ? '        ' : '    ';
        foreach ($call as $line) {
            $lines[] = $pad . $line;
        }
        if ($nested) {
            $lines[] = '    }';
        }
        $lines[] = '}';
        return $lines;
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
                default => $this->renderReadExpr($mapper, $resultMap, $entityVar, $source),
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
        array_push($lines, ...$this->renderWriteKeyCheck($mapper, $resultMap));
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
            $read = $this->renderReadExpr($mapper, $resultMap, '$entity', $version);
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

    /** @return string[] */
    private function renderRelationStatementCall(
        MapperIr $mapper,
        RelationWriteStep $step,
        ResultMapIr $owner,
        string $ownerVar,
    ): array {
        [, $args] = $this->renderRelationArguments($mapper, $step, $owner, $ownerVar);
        $argsList = implode(', ', $args);
        return ["\$this->{$step->method}({$argsList});"];
    }

    /** @return array{string[],string[]} Prepare owner arguments once outside the child loop. */
    private function renderRelationArguments(
        MapperIr $mapper,
        RelationWriteStep $step,
        ResultMapIr $owner,
        string $ownerVar,
        ?string $childVar = null,
        int $counter = 0,
    ): array {
        $setup = $args = [];
        foreach ($step->arguments as ['child' => $child, 'property' => $property]) {
            $map = $child ? $step->target : $owner;
            $object = $child ? $childVar : $ownerVar;
            $value = $property === null ? $object : $this->renderReadExpr($mapper, $map, $object, $property);
            if (!$child && $childVar !== null) {
                $var = '$__arg' . $counter . '_' . count($setup);
                $setup[] = "{$var} = {$value};";
                $value = $var;
            }
            $args[] = $value;
        }
        return [$setup, $args];
    }

    private function renderReadExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $property
    ): string {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $embeddable = $resultMap->findEmbeddable($root);
            if ($embeddable === null) {
                throw new \RuntimeException("Unknown embeddable '{$root}' in resultMap '{$resultMap->getId()}'");
            }
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                throw new \RuntimeException("Unknown embeddableMap '{$embeddable->getMapId()}'");
            }
            $rootExpr = $this->context->renderMappedRead($mapper, $resultMap, $entityVar, $root);
            $tempVar = '$__emb' . $this->embeddableCounter++;
            $childExpr = $this->context->renderMappedRead($mapper, $embeddableMap, $tempVar, $child);
            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }
        return $this->context->renderMappedRead($mapper, $resultMap, $entityVar, $property);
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

    /** @return string[] */
    private function renderUpdateCacheSync(
        MapperIr $mapper,
        ResultMapIr $map,
        ?string $client,
        string $written
    ): array {
        $lines = [
            'if ($__key !== null) {',
            '    $__tx = ' . $this->transactionExpr($client) . ';',
        ];
        foreach ($this->renderStoredIdentity($mapper, $map, $client, false, $written) as $line) {
            $lines[] = '    ' . $line;
        }
        $lines[] = '}';
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderEntityCacheSyncAfterWrite(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $keyExpr,
        ?string $writeClient
    ): array {
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $setup = [];
        $action = ["\$this->l2EntityCacheEvict({$identityTypeLiteral}, {$keyExpr});"];
        $captureVars = [$keyExpr];

        $refreshPlan = $this->writes[$resultMap->getId()]->refresh;
        if ($refreshPlan !== null) {
            $argVars = [];
            foreach ($refreshPlan->paramPropertyMap as $idx => $entry) {
                $argVar = '$__cacheArg' . $idx;
                $setup[] = "{$argVar} = " . $this->renderReadExpr($mapper, $resultMap, $entityVar, $entry['property']) . ';';
                $argVars[] = $argVar;
            }
            $argsList = implode(', ', $argVars);
            $methodName = $refreshPlan->statementId;
            $action = [
                'try {',
                "    \$__cacheRefreshRows = \$this->dataAccess->{$methodName}({$argsList});",
                '    $__cacheRefreshRow = is_array($__cacheRefreshRows) ? ($__cacheRefreshRows[0] ?? null) : null;',
                '    if (is_array($__cacheRefreshRow)) {',
                "        \$this->l2EntityCacheStoreRow({$identityTypeLiteral}, {$keyExpr}, \$__cacheRefreshRow);",
                '    } else {',
                "        \$this->l2EntityCacheEvict({$identityTypeLiteral}, {$keyExpr});",
                '    }',
                '} catch (\\Throwable) {',
                "    \$this->l2EntityCacheEvict({$identityTypeLiteral}, {$keyExpr});",
                '}',
            ];
            $captureVars = array_merge($captureVars, $argVars);
        }

        return [...$setup, ...$this->l2CacheSyncRenderer->renderSyncAction([], $action, $captureVars, $writeClient)];
    }

    /**
     * @param list<WriteGraphEvictionPlan> $plans
     * @return array{string[], string[]}
     */
    private function renderCollectionEvictions(
        MapperIr $mapper,
        ResultMapIr $map,
        array $plans,
        string $entityVar,
        ?string $writeClient,
        ?string $fieldsVar = null,
    ): array {
        if ($plans === []) {
            return [[], []];
        }

        $setup = $action = $captures = [];
        if (array_any($plans, static fn(WriteGraphEvictionPlan $plan): bool => $plan->snapshotFields !== null)) {
            $type = $this->context->identityTypeLiteral($map);
            $setup[] = "\$__collectionSnapshot = \$this->snapshotStore->get({$type}, \$__key);";
        }
        $counter = 0;
        foreach ($plans as $plan) {
            $owner = $plan->side === CrudSide::OWNER;
            if (!$owner) {
                // Lookup temporaries share a namespace across both sides of a self-relation.
                $counter = max(1000, $counter);
            }
            $counter++;
            $order = array_keys($plan->currentProperties);
            $recovery = match ($plan->path) {
                WriteGraphEmissionPath::NO_SNAPSHOT_EVICT_CURRENT,
                WriteGraphEmissionPath::SNAPSHOT_MISS_GUARDED => null,
                WriteGraphEmissionPath::SNAPSHOT_MISS_WHERE_DUAL => $this->renderWhereKey(
                    $plan, $mapper, $map, $entityVar, $counter,
                ),
                WriteGraphEmissionPath::SNAPSHOT_MISS_LOOKUP_DUAL,
                WriteGraphEmissionPath::NO_SNAPSHOT_DELETE_LOOKUP_DUAL => $this->renderLookupKey(
                    $plan->lookup, $mapper, $map, $entityVar, $counter,
                ),
            };

            $prefix = $owner ? '$__colCache' : '$__colCacheTarget';
            $currentSetup = $current = [];
            foreach ($order as $idx => $name) {
                $arg = $prefix . 'Arg' . $counter . '_' . $idx;
                $currentSetup[] = "{$arg} = " . $this->renderReadExpr($mapper, $map, $entityVar, $plan->currentProperties[$name]) . ';';
                $current[$name] = $arg;
            }
            $previous = $plan->snapshotFields === null ? null : $this->l2CacheSyncRenderer->renderSnapshotKey(
                $plan->snapshotFields, '$__collectionSnapshot', $prefix . 'OldArg', $counter,
            );
            [$prepare, $evict, $vars] = $this->l2CacheSyncRenderer->renderKeyEviction(
                $plan->relationId, $order, $counter, [$currentSetup, $current],
                $previous, $recovery, $plan->maskFields, $fieldsVar,
            );
            array_push($setup, ...$prepare);
            array_push($captures, ...$vars);
            array_push($action, ...$evict);
        }

        return [$setup, $this->l2CacheSyncRenderer->renderSyncAction([], $action, $captures, $writeClient)];
    }

    /** @return ResolvedKey */
    private function renderWhereKey(
        WriteGraphEvictionPlan $plan,
        MapperIr $mapper,
        ResultMapIr $map,
        string $entityVar,
        int $counter,
    ): array {
        $prefix = $plan->side === CrudSide::OWNER ? '$__colCacheOwnerWhereArg' : '$__colCacheTargetWhereArg';
        $setup = $args = [];
        foreach (array_keys($plan->currentProperties) as $idx => $name) {
            $arg = $prefix . $counter . '_' . $idx;
            $setup[] = "{$arg} = " . $this->renderReadExpr($mapper, $map, $entityVar, $plan->whereProperties[$name]) . ';';
            $args[$name] = $arg;
        }
        return [$setup, $args];
    }

    /** @return ResolvedKey */
    private function renderLookupKey(
        LookupOldKeyPlan $plan,
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        int $counter,
    ): array {
        $expressions = [];
        foreach ($plan->lookupArgs as $arg) {
            $expressions[] = $this->renderReadExpr($mapper, $resultMap, $entityVar, $arg['property']);
        }

        return $this->l2CacheSyncRenderer->renderLookupKey($plan, $expressions, '$__colCacheTargetLookupOldArg', $counter);
    }

    private function transactionExpr(?string $client): string
    {
        return $client === null
            ? 'null'
            : '$this->dataAccess->transactionExecutor(' . var_export($client, true) . ')';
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

        $body = CodeWriter::fromLines($lines);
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

        $body = CodeWriter::fromLines($lines);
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

        $body = CodeWriter::fromLines($lines);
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
        $body = CodeWriter::fromLines($lines);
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
                $readExpr = $this->renderReadExpr($mapper, $resultMap, '$entity', $idProperty);
                $lines[] = "        return {$readExpr};";
            } else {
                $parts = [];
                foreach ($idProperties as $index => $idProperty) {
                    $var = '$id' . $index;
                    $readExpr = $this->renderReadExpr($mapper, $resultMap, '$entity', $idProperty);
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

        $body = CodeWriter::fromLines($lines);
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

        $body = CodeWriter::fromLines($lines);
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

        $body = CodeWriter::fromLines($lines);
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

        $body = CodeWriter::fromLines($lines);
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
            $supported = $this->writes[$resultMap->getId()]->fields->fullOnlyStatement === null ? 'true' : 'false';
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $supported . ',';
        }
        $lines[] = '];';
        $lines[] = 'return $__map[$entity::class] ?? false;';

        $body = CodeWriter::fromLines($lines);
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
            $literal = $this->renderFieldMask($this->writes[$resultMap->getId()]->fields->allowlist);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $literal . ',';
        }
        $lines[] = '];';
        $lines[] = 'return $__map[$entity::class] ?? null;';

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function updateFieldsAllowlist(object \$entity): ?array
    {
{$body}
    }
PHP;
    }
}
