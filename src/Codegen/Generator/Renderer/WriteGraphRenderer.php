<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Generator\Planner\CollectionCacheMutationPlanner;
use Archetype\Codegen\Generator\Planner\CrudSide;
use Archetype\Codegen\Generator\Planner\CurrentKeyMode;
use Archetype\Codegen\Generator\Planner\OwnedBatchPlanner;
use Archetype\Codegen\Generator\Planner\WriteGraphPlan;
use Archetype\Codegen\Generator\Planner\WriteGraphEmissionPath;
use Archetype\Codegen\Generator\Planner\WriteGraphEvictionPlan;
use Archetype\Codegen\Generator\Planner\LookupOldKeyPlan;
use Archetype\Codegen\Generator\Planner\WhereOldKeyPlan;
use Archetype\Codegen\Generator\Planner\UpdateFieldPlan;
use Archetype\Codegen\Generator\Planner\UpdateFieldPlanner;
use Archetype\Codegen\Generator\Planner\WriteMapColumnPlanner;
use Archetype\Codegen\Generator\ResultMapTokenPropertyResolver;
use Archetype\Codegen\Generator\WriteMapPropertyMatcher;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;

final class WriteGraphRenderer
{
    private const int DEFAULT_BATCH_CHUNK = 1000;
    private int $embeddableCounter = 0;
    private WriteGraphPlan $graph;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly CollectionCacheMutationPlanner $mutationPlanner,
        private readonly L2CollectionCachePlanner $collectionCachePlanner,
        private readonly L2CacheSyncRenderer $l2CacheSyncRenderer,
        private readonly \Archetype\Codegen\Generator\Planner\EntityCacheRefreshPlanner $entityCacheRefreshPlanner,
    ) {}

    /**
     * @return string[]
     */
    public function render(MapperIr $mapper, WriteGraphPlan $graph): array
    {
        $this->embeddableCounter = 0;
        $this->graph = $graph;
        $methods = [];
        $plans = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            $updates = [];
            foreach ($resultMap->getUpdateIds() as $id) {
                $updates[] = $this->requireStatement($mapper, $id, StatementIr::KIND_UPDATE);
            }
            $plans[$resultMap->getId()] = UpdateFieldPlanner::plan($mapper, $resultMap, $updates);
        }
        foreach ($mapper->getResultMaps() as $resultMap) {
            $mapId = $resultMap->getId();
            $plan = $plans[$mapId];
            $owned = $graph->owned[$mapId];
            $insertIds = $resultMap->getInsertIds();
            if ($insertIds !== []) {
                $methods[] = $this->renderInsertGraph($mapper, $resultMap, $insertIds, $plan, $owned);
            }
            if ($plan->statements !== [] || isset($graph->relationUpdates[$mapId])) {
                $methods[] = $this->renderUpdateGraph($mapper, $resultMap, $plans, $owned);
            }
            if (isset($graph->partialRelationUpdates[$mapId])) {
                $methods[] = $this->renderUpdateGraph($mapper, $resultMap, $plans, $owned, partial: true);
            }
            if ($plan->statements !== []) {
                $methods[] = $this->renderUpdateSelf($mapper, $resultMap, $plan);
                $methods[] = $this->renderUpdateFields($mapper, $resultMap, $plan);
                $methods[] = $this->renderSupportsUpdateFields($resultMap, $plan);
                $methods[] = $this->renderUpdateFieldsAllowlist($resultMap, $plan);
            }
            $methods[] = $this->renderPersistMissingId($resultMap);
            $methods[] = $this->renderSnapshot($mapper, $resultMap, $plan);
            $deleteIds = $resultMap->getDeleteIds();
            if ($deleteIds !== []) {
                $methods[] = $this->renderDeleteGraph($mapper, $resultMap, $deleteIds, $owned);
            }
            foreach ($graph->orphanOwners[$mapId] ?? [] as $relation) {
                $statement = $this->requireStatement($mapper, (string)$relation->getOrphanRemovalByOwnerId(), StatementIr::KIND_DELETE);
                $methods[] = $this->renderOrphanRemovalByOwnerMethod($mapper, $resultMap, $relation, $statement);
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
        $methods[] = $this->renderInterfaceSupportsFieldUpdate($mapper, $plans);
        $methods[] = $this->renderInterfaceUpdateFieldsAllowlistUnified($mapper, $plans);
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
     * @param string[] $insertIds
     * @param array<string, list<RelationMapIr>> $owned
     */
    private function renderInsertGraph(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $insertIds,
        UpdateFieldPlan $plan,
        array $owned
    ): string {
        $primaryId = $insertIds[0] ?? null;
        if ($primaryId === null) {
            throw new \RuntimeException('Insert statements list must not be empty.');
        }
        $statement = $this->requireStatement($mapper, $primaryId, StatementIr::KIND_INSERT);
        $methodName = $this->context->insertGraphMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $identityKeyLines = $this->context->renderIdentityKeyLines($mapper, $resultMap, $entityVar);
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $cacheSyncClient = $statement->getClient();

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
        $call = $this->renderStatementCall($mapper, $statement, $resultMap, $entityVar, $captureKey ? '$__insertResult' : null);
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
        if (count($insertIds) > 1) {
            foreach (array_slice($insertIds, 1) as $insertId) {
                $extra = $this->requireStatement($mapper, $insertId, StatementIr::KIND_INSERT);
                if ($cacheSyncClient !== null && $cacheSyncClient !== $extra->getClient()) {
                    $cacheSyncClient = null;
                }
                $lines = array_merge(
                    $lines,
                    $this->renderNextStatementCheck($resultMap),
                    $this->renderStatementCall($mapper, $extra, $resultMap, $entityVar),
                    $this->renderWriteKeyCheck($mapper, $resultMap)
                );
            }
        }
        if ($identityKeyLines !== []) {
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
        $lines = array_merge(
            $lines,
            $this->renderCollectionCacheSyncAfterWrite(
                $mapper,
                $resultMap,
                null,
                StatementIr::KIND_INSERT,
                $entityVar,
                true,
            )
        );

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param array<string, UpdateFieldPlan> $plans
     * @param array<string, list<RelationMapIr>> $owned
     */
    private function renderUpdateGraph(
        MapperIr $mapper,
        ResultMapIr $map,
        array $plans,
        array $owned,
        bool $partial = false
    ): string {
        $plan = $plans[$map->getId()];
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
            array_push($lines, ...$this->renderOwnedRelations($mapper, $map, $owned['update_before'], StatementIr::KIND_UPDATE, $plans));
            array_push($lines, ...$this->renderWriteKeyCheck($mapper, $map));
        }
        if ($partial) {
            $update = $this->context->updateFieldsMethodName($map);
            $lines[] = "\$written = \$this->{$update}(\$entity, \$fields);";
        } elseif ($plan->statements !== []) {
            $update = $this->context->updateSelfMethodName($map);
            $lines[] = "\$this->{$update}(\$entity);";
        }
        array_push($lines, ...$this->renderOwnedRelations($mapper, $map, $owned['update_after'], StatementIr::KIND_UPDATE, $plans));
        if ($replace !== [] && $owned['update_after'] !== []) {
            array_push($lines, ...$this->renderWriteKeyCheck($mapper, $map));
        }
        array_push($lines, ...$replace);
        if ($plan->statements === []) {
            array_push($lines, ...$this->renderCollectionCacheSyncAfterWrite(
                $mapper, $map, null, StatementIr::KIND_UPDATE, '$entity', true
            ));
        }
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

    private function renderUpdateSelf(MapperIr $mapper, ResultMapIr $resultMap, UpdateFieldPlan $plan): string
    {
        $methodName = $this->context->updateSelfMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $usesOwnerCollectionCache = $this->usesOwnerCollectionCache($mapper, $resultMap);
        $usesTargetCollectionCache = $this->usesTargetCollectionCache($mapper, $resultMap);
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $cacheIdentityKeyLines = $this->renderWriteIdentity($mapper, $resultMap, $entityVar, forUpdate: true);
        $usesCollectionCacheKeyEviction = $cacheIdentityKeyLines !== []
            && ($usesOwnerCollectionCache || $usesTargetCollectionCache);
        $statements = $plan->statements;
        $cacheSyncClient = $this->resolveWriteClient($statements);
        $lines = [];
        $collectionFieldsVar = null;
        if ($plan->masks !== [] && ($usesOwnerCollectionCache || $usesTargetCollectionCache)) {
            $collectionFieldsVar = '$__collectionFields';
            $fields = array_replace([], ...array_values($plan->masks));
            $lines[] = $collectionFieldsVar . ' = ' . $this->renderFieldMask($fields) . ';';
        }
        if ($cacheIdentityKeyLines !== []) {
            $lines = array_merge($lines, $cacheIdentityKeyLines);
            if ($usesCollectionCacheKeyEviction) {
                $lines[] = "\$__collectionSnapshot = \$this->snapshotStore->get({$identityTypeLiteral}, \$__key);";
            }
        }
        [$collectionCacheSetup, $collectionCacheAction] = $this->renderCollectionCacheSyncAfterWriteParts(
            $mapper,
            $resultMap,
            $cacheSyncClient,
            StatementIr::KIND_UPDATE,
            $entityVar,
            $usesCollectionCacheKeyEviction,
            $usesCollectionCacheKeyEviction ? '$__collectionSnapshot' : null,
            $collectionFieldsVar,
        );
        $lines = array_merge($lines, $collectionCacheSetup);

        foreach ($statements as $index => $statement) {
            if ($index > 0) {
                array_push($lines, ...$this->renderNextStatementCheck($resultMap));
            }
            $extraArgs = [];
            if (isset($plan->masks[$statement->getId()])) {
                $extraArgs['fields'] = $this->renderFieldMask($plan->masks[$statement->getId()]);
            }
            array_push($lines, ...$this->renderUpdateStatement($mapper, $resultMap, $statement, $extraArgs));
        }
        if ($cacheIdentityKeyLines !== []) {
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

    private function renderUpdateFields(MapperIr $mapper, ResultMapIr $resultMap, UpdateFieldPlan $plan): string
    {
        $methodName = $this->context->updateFieldsMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $usesOwnerCollectionCache = $this->usesOwnerCollectionCache($mapper, $resultMap);
        $usesTargetCollectionCache = $this->usesTargetCollectionCache($mapper, $resultMap);
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $cacheIdentityKeyLines = $this->renderWriteIdentity($mapper, $resultMap, $entityVar, forUpdate: true);
        $usesCollectionCacheKeyEviction = $cacheIdentityKeyLines !== []
            && ($usesOwnerCollectionCache || $usesTargetCollectionCache);
        $statements = $plan->statements;
        $cacheSyncClient = $this->resolveWriteClient($statements);

        if ($plan->fullOnlyStatement !== null) {
            $message = var_export("Partial update requires 'fields' param for {$plan->fullOnlyStatement}.", true);
            return <<<PHP
    public function {$methodName}({$entityType} \$entity, array \$fields): array
    {
        throw new \\RuntimeException({$message});
    }
PHP;
        }

        $versionProperty = $plan->optimistic?->getVersionProperty();
        $allowed = $this->renderFieldMask($plan->allowlist);
        $lines = [
            "foreach (array_diff_key(\$fields, {$allowed}) as \$__unknown => \$_) {",
            '    unset($fields[$__unknown]);',
            '}',
            'if ($fields === []) {',
            '    return [];',
            '}',
        ];
        if ($cacheIdentityKeyLines !== []) {
            $lines = array_merge($lines, $cacheIdentityKeyLines);
            if ($usesCollectionCacheKeyEviction) {
                $lines[] = "\$__collectionSnapshot = \$this->snapshotStore->get({$identityTypeLiteral}, \$__key);";
            }
        }
        if ($versionProperty !== null) {
            $propExpr = var_export($versionProperty, true);
            $lines[] = "if (!array_key_exists({$propExpr}, \$fields)) {";
            $lines[] = "    \$fields[{$propExpr}] = true;";
            $lines[] = "}";
        }
        [$collectionCacheSetup, $collectionCacheAction] = $this->renderCollectionCacheSyncAfterWriteParts(
            $mapper,
            $resultMap,
            $cacheSyncClient,
            StatementIr::KIND_UPDATE,
            $entityVar,
            $usesCollectionCacheKeyEviction,
            $usesCollectionCacheKeyEviction ? '$__collectionSnapshot' : null,
            '$fields',
        );
        $lines = array_merge($lines, $collectionCacheSetup);

        foreach ($statements as $index => $statement) {
            $mask = $plan->masks[$statement->getId()];
            $restricted = $mask != $plan->allowlist;
            if ($restricted) {
                $lines[] = '$__fields = array_intersect_key($fields, ' . $this->renderFieldMask($mask) . ');';
                $lines[] = 'if ($__fields !== []) {';
            }
            if ($index > 0) {
                array_push($lines, ...$this->renderNextStatementCheck($resultMap));
            }
            $extraArgs = ['fields' => $restricted ? '$__fields' : '$fields'];
            array_push($lines, ...$this->renderUpdateStatement($mapper, $resultMap, $statement, $extraArgs));
            if ($restricted) {
                $lines[] = '}';
            }
        }
        if ($cacheIdentityKeyLines !== []) {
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
     * @param string[] $deleteIds
     * @param array<string, list<RelationMapIr>> $owned
     */
    private function renderDeleteGraph(MapperIr $mapper, ResultMapIr $resultMap, array $deleteIds, array $owned): string
    {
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
        [$collectionCacheSetup, $collectionCacheAction] = $this->renderCollectionCacheSyncAfterWriteParts(
            $mapper,
            $resultMap,
            null,
            StatementIr::KIND_DELETE,
            $entityVar,
            true,
        );
        $lines = array_merge($lines, $collectionCacheSetup);
        $deleteStatements = [];
        foreach ($deleteIds as $deleteId) {
            $statement = $this->requireStatement($mapper, $deleteId, StatementIr::KIND_DELETE);
            $deleteStatements[] = $statement;
            array_push($lines, ...$this->renderStatementCall($mapper, $statement, $resultMap, $entityVar));
            array_push($lines, ...$this->renderWriteKeyCheck($mapper, $resultMap));
        }
        if ($identityKeyLines !== []) {
            $lines[] = "if (\$__key !== null) {";
            $client = $this->resolveWriteClient($deleteStatements);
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
        $lines = array_merge($lines, $this->renderCollectionCacheSyncAfterWrite($mapper, $ownerMap, null, StatementIr::KIND_DELETE));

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
        RelationMapIr $relation,
        StatementIr $statement
    ): string {
        $methodName = $this->context->orphanRemovalByOwnerMethodName($ownerMap, $relation->getProperty());
        $ownerType = '\\' . ltrim($ownerMap->getType(), '\\');
        $ownerVar = '$owner';

        $lines = array_merge(
            $this->renderWriteIdentity($mapper, $ownerMap, $ownerVar),
            $this->renderRelationStatementCall($mapper, $statement, $ownerMap, $ownerVar, null, null)
        );
        $target = $mapper->relationTarget($relation);
        if ($target !== null && $target->getIdProperties() !== []) {
            $client = $statement->getClient();
            $lines[] = '$__tx = ' . $this->transactionExpr($client) . ';';
            array_push($lines, ...$this->renderIdentityEviction($target, $client, null));
        }
        $lines = array_merge($lines, $this->renderCollectionCacheSyncAfterWrite($mapper, $ownerMap, $statement->getClient(), StatementIr::KIND_DELETE, $ownerVar, true));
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
     * @param array<string, UpdateFieldPlan> $plans
     * @return string[]
     */
    private function renderOwnedRelations(
        MapperIr $mapper,
        ResultMapIr $owner,
        array $relations,
        string $kind,
        array $plans = []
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
                $mask = null;
                if ($kind === StatementIr::KIND_UPDATE) {
                    $statement = $this->requireStatement($mapper, $batch, $kind);
                    $mask = OwnedBatchPlanner::updateMask($statement, $target, $plans[$target->getId()]);
                }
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
            $target = $mapper->relationTarget($relation);
            $batch = $relation->getDetachBatchId();
            if ($batch !== null) {
                $relVar = '$__rel' . $counter;
                $lines[] = $relVar . ' = ' . $this->renderReadExpr($mapper, $resultMap, $entityVar, $relation->getProperty()) . ';';
                array_push($lines, ...$this->renderOwnedBatch($mapper, $resultMap, $relation, $relVar, $batch, $counter));
            } elseif (($id = $relation->getDetachId()) !== null) {
                array_push($lines, ...$this->renderRelationStatementLoop(
                    $mapper, $resultMap, $relation, $this->requireDetachStatement($mapper, $id),
                    $entityVar, $target, $counter, 'detach'
                ));
            }
        }
        return $lines;
    }

    /**
     * @return RelationMapIr[]
     */
    private function collectLinkRelations(ResultMapIr $resultMap): array
    {
        $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
        $links = [];
        foreach ($relations as $relation) {
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_LINK) {
                continue;
            }
            $links[] = $relation;
        }
        return $links;
    }

    /**
     * @return string[]
     */
    private function renderLinkInsertRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        $counter = 0;
        foreach ($this->collectLinkRelations($resultMap) as $relation) {
            $linkId = $relation->getLinkId();
            if ($linkId === null) {
                continue;
            }
            $statement = $this->requireStatement($mapper, $linkId, StatementIr::KIND_INSERT);
            $target = $mapper->relationTarget($relation);
            $counter++;
            $lines = array_merge(
                $lines,
                $this->renderRelationStatementLoop(
                    $mapper,
                    $resultMap,
                    $relation,
                    $statement,
                    $entityVar,
                    $target,
                    $counter,
                    'link'
                )
            );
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
        foreach ($this->collectLinkRelations($map) as $index => $relation) {
            $counter = $index + 1;
            $target = $mapper->relationTarget($relation);
            $link = $this->requireStatement($mapper, (string)$relation->getLinkId(), StatementIr::KIND_INSERT);
            $unlinkId = $relation->getUnlinkByOwnerId();
            $input = null;
            if ($unlinkId !== null) {
                $unlink = $this->requireDetachStatement($mapper, $unlinkId);
                if ($this->relationStatementNeedsChild($mapper, $unlink, $map, $target)) {
                    throw new \RuntimeException(
                        "unlinkByOwner statement '{$unlinkId}' requires relation '{$relation->getProperty()}' to avoid child params"
                    );
                }
                if ($target !== null && $this->relationStatementNeedsChild($mapper, $link, $map, $target)) {
                    $input = '$__links' . $counter;
                    $read = $this->renderReadExpr($mapper, $map, $owner, $relation->getProperty());
                    array_push($prepare, ...$this->renderReplacementInput($mapper, $map, $relation, $target, $read, $input));
                }
                array_push($writes, ...$this->renderRelationStatementCall($mapper, $unlink, $map, $owner, null, null));
                array_push($writes, ...$this->renderWriteKeyCheck($mapper, $map));
            }
            array_push($writes, ...$this->renderRelationStatementLoop(
                $mapper, $map, $relation, $link, $owner, $target, $counter, 'link', $input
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
        foreach ($this->collectLinkRelations($resultMap) as $relation) {
            $target = $mapper->relationTarget($relation);
            $unlinkByOwnerId = $relation->getUnlinkByOwnerId();
            if ($unlinkByOwnerId !== null) {
                $statement = $mapper->getStatement($unlinkByOwnerId);
                if ($statement === null) {
                    throw new \RuntimeException("Missing statement '{$unlinkByOwnerId}'");
                }
                $needsChild = $this->relationStatementNeedsChild($mapper, $statement, $resultMap, $target);
                if ($needsChild) {
                    throw new \RuntimeException(
                        "unlinkByOwner statement '{$unlinkByOwnerId}' requires relation '{$relation->getProperty()}' to avoid child params"
                    );
                }
                $lines = array_merge(
                    $lines,
                    $this->renderRelationStatementCall($mapper, $statement, $resultMap, $entityVar, null, null)
                );
                continue;
            }
            $unlinkId = $relation->getUnlinkId();
            if ($unlinkId === null) {
                continue;
            }
            $statement = $mapper->getStatement($unlinkId);
            if ($statement === null) {
                throw new \RuntimeException("Missing statement '{$unlinkId}'");
            }
            $counter++;
            $lines = array_merge(
                $lines,
                $this->renderRelationStatementLoop(
                    $mapper,
                    $resultMap,
                    $relation,
                    $statement,
                    $entityVar,
                    $target,
                    $counter,
                    'unlink'
                )
            );
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderRelationStatementLoop(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation,
        StatementIr $statement,
        string $ownerVar,
        ?ResultMapIr $target,
        int $counter,
        string $label,
        ?string $input = null
    ): array {
        $detach = $label === 'detach' && $target !== null && $target->getIdProperties() !== [];
        $client = $statement->getClient();
        if (!$this->relationStatementNeedsChild($mapper, $statement, $ownerMap, $target)) {
            $lines = $this->renderRelationStatementCall($mapper, $statement, $ownerMap, $ownerVar, null, null);
            if ($detach) {
                $lines[] = '$__tx = ' . $this->transactionExpr($client) . ';';
                array_push($lines, ...$this->renderIdentityEviction($target, $client, null));
            }
            return $lines;
        }
        if ($target === null) {
            throw new \RuntimeException(
                "{$label} statement '{$statement->getId()}' requires relation '{$relation->getProperty()}' to define resultMap"
            );
        }
        $relVar = '$__rel' . $counter;
        $single = $input === null && $relation->getKind() === RelationMapIr::KIND_ASSOCIATION;
        $childVar = $single ? $relVar : '$__item' . $counter;
        [$specs, ] = $this->relationStatementArgSpecs(
            $mapper,
            $statement,
            $ownerMap,
            $ownerVar,
            $target,
            $childVar
        );
        [$lines, $args] = $this->splitRelationArgSpecs($specs, $counter);
        $argsList = $this->context->renderArgsListFromStrings($args);
        $method = $this->graph->dmlMethod($statement->getId());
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

    private function relationStatementNeedsChild(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        ?ResultMapIr $childMap
    ): bool {
        [, $needsChild] = $this->relationStatementArgSpecs(
            $mapper,
            $statement,
            $ownerMap,
            '$__owner',
            $childMap,
            '$__child'
        );
        return $needsChild;
    }

    /**
     * @param array<string, string> $extraArgs
     * @return string[]
     */
    private function renderStatementCall(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $entityVar,
        ?string $result = null,
        array $extraArgs = []
    ): array {
        $args = $this->renderStatementArgs($mapper, $statement, $resultMap, $entityVar, $extraArgs);
        $argsList = $this->context->renderArgsListFromStrings($args);
        $viaMapper = WriteGraphPlan::usesMapper($resultMap, $statement);
        $target = $viaMapper ? '$this' : '$this->dataAccess';
        $method = $viaMapper ? $this->graph->dmlMethod($statement->getId()) : $statement->getId();
        $assign = $result === null ? '' : "{$result} = ";
        return ["{$assign}{$target}->{$method}({$argsList});"];
    }

    /**
     * @param array<string, string> $extraArgs
     * @return string[]
     */
    private function renderUpdateStatement(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        StatementIr $statement,
        array $extraArgs
    ): array {
        $optimistic = $statement->isOptimisticLock();
        $lines = $this->renderStatementCall(
            $mapper, $statement, $resultMap, '$entity', $optimistic ? '$__result' : null, $extraArgs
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

        $version = $statement->getVersionProperty();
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

    /**
     * @return string[]
     */
    private function renderRelationStatementCall(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        string $ownerVar,
        ?ResultMapIr $childMap,
        ?string $childVar
    ): array {
        [$args, ] = $this->relationStatementArgs($mapper, $statement, $ownerMap, $ownerVar, $childMap, $childVar);
        $argsList = $this->context->renderArgsListFromStrings($args);
        $method = $this->graph->dmlMethod($statement->getId());
        return ["\$this->{$method}({$argsList});"];
    }

    /**
     * @return array{0:string[],1:bool}
     */
    private function relationStatementArgs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        string $ownerVar,
        ?ResultMapIr $childMap,
        ?string $childVar
    ): array {
        [$specs, $needsChild] = $this->relationStatementArgSpecs(
            $mapper,
            $statement,
            $ownerMap,
            $ownerVar,
            $childMap,
            $childVar
        );
        $args = [];
        foreach ($specs as $spec) {
            $args[] = $spec['expr'];
        }
        return [$args, $needsChild];
    }

    /**
     * @return array{0:array<int,array{expr:string,needsChild:bool}>,1:bool}
     */
    private function relationStatementArgSpecs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        string $ownerVar,
        ?ResultMapIr $childMap,
        ?string $childVar
    ): array {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            throw new \RuntimeException(
                "CRUD graph requires interface method for statement '{$statement->getId()}'"
            );
        }
        $paramOrder = $statement->getParamOrder();
        $ownerClass = $this->normalizeClassName($ownerMap->getType());
        $childClass = $childMap !== null ? $this->normalizeClassName($childMap->getType()) : null;
        $paramTypes = [];
        foreach ($method->getParameters() as $param) {
            $paramTypes[$param->getName()] = $param->getType();
        }

        $ownerParam = null;
        $childParam = null;
        foreach ($paramOrder as $name) {
            $type = $paramTypes[$name] ?? null;
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $this->normalizeClassName($type->getName());
                if ($typeName === $ownerClass) {
                    if ($ownerParam !== null) {
                        throw new \RuntimeException(
                            "Multiple owner params in statement '{$statement->getId()}'"
                        );
                    }
                    $ownerParam = $name;
                    continue;
                }
                if ($childClass !== null && $typeName === $childClass) {
                    if ($childParam !== null) {
                        throw new \RuntimeException(
                            "Multiple child params in statement '{$statement->getId()}'"
                        );
                    }
                    $childParam = $name;
                    continue;
                }
                throw new \RuntimeException(
                    "Unsupported param type '{$type->getName()}' in statement '{$statement->getId()}'"
                );
            }
        }

        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = WriteMapColumnPlanner::properties($mapper, $writeMap);
        $writeMapTarget = null;
        $writeMapAmbiguous = false;
        if ($writeMap !== null) {
            $writeMapType = $this->normalizeClassName($writeMap->getType());
            $ownerMatch = $writeMapType === $ownerClass;
            $childMatch = $childClass !== null && $writeMapType === $childClass;
            if ($ownerMatch && $childMatch) {
                $writeParam = $statement->getWriteParam();
                if ($writeParam === $ownerParam) {
                    $writeMapTarget = 'owner';
                } elseif ($writeParam === $childParam) {
                    $writeMapTarget = 'child';
                }
                if ($writeMapTarget === null) {
                    $writeMapAmbiguous = true;
                }
            } elseif ($ownerMatch) {
                $writeMapTarget = 'owner';
            } elseif ($childMatch) {
                $writeMapTarget = 'child';
            }
        }

        $ownerFields = $this->resultMapFieldProperties($ownerMap);
        $childFields = $childMap !== null ? $this->resultMapFieldProperties($childMap) : [];
        $args = [];
        $needsChild = false;
        foreach ($paramOrder as $name) {
            if ($name === $ownerParam) {
                $args[] = ['expr' => $ownerVar, 'needsChild' => false];
                continue;
            }
            if ($name === $childParam) {
                if ($childVar === null) {
                    throw new \RuntimeException(
                        "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                    );
                }
                $args[] = ['expr' => $childVar, 'needsChild' => true];
                $needsChild = true;
                continue;
            }
            $inOwner = isset($ownerFields[$name]);
            $inChild = $childMap !== null && isset($childFields[$name]);
            if ($inOwner && $inChild) {
                if ($writeMapTarget !== null && isset($writeMapColumns[$name])) {
                    $prop = $writeMapColumns[$name];
                    if ($writeMapTarget === 'owner') {
                        $args[] = [
                            'expr' => $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $prop),
                            'needsChild' => false,
                        ];
                        continue;
                    }
                    if ($childVar === null) {
                        throw new \RuntimeException(
                            "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                        );
                    }
                    $args[] = [
                        'expr' => $this->renderReadExpr($mapper, $childMap, $childVar, $prop),
                        'needsChild' => true,
                    ];
                    $needsChild = true;
                    continue;
                }
                if ($writeMapAmbiguous && isset($writeMapColumns[$name])) {
                    throw new \RuntimeException(
                        "writeMap '{$writeMap->getId()}' is ambiguous for statement '{$statement->getId()}'"
                    );
                }
                throw new \RuntimeException(
                    "Ambiguous param '{$name}' for statement '{$statement->getId()}'"
                );
            }
            if ($inOwner) {
                $args[] = [
                    'expr' => $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $name),
                    'needsChild' => false,
                ];
                continue;
            }
            if ($inChild) {
                if ($childVar === null) {
                    throw new \RuntimeException(
                        "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                    );
                }
                $args[] = [
                    'expr' => $this->renderReadExpr($mapper, $childMap, $childVar, $name),
                    'needsChild' => true,
                ];
                $needsChild = true;
                continue;
            }
            if ($writeMapTarget !== null && isset($writeMapColumns[$name])) {
                $prop = $writeMapColumns[$name];
                if ($writeMapTarget === 'owner') {
                    $args[] = [
                        'expr' => $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $prop),
                        'needsChild' => false,
                    ];
                    continue;
                }
                if ($childVar === null) {
                    throw new \RuntimeException(
                        "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                    );
                }
                $args[] = [
                    'expr' => $this->renderReadExpr($mapper, $childMap, $childVar, $prop),
                    'needsChild' => true,
                ];
                $needsChild = true;
                continue;
            }
            if ($writeMapAmbiguous && isset($writeMapColumns[$name])) {
                throw new \RuntimeException(
                    "writeMap '{$writeMap->getId()}' is ambiguous for statement '{$statement->getId()}'"
                );
            }
            throw new \RuntimeException(
                "Cannot map param '{$name}' for statement '{$statement->getId()}'"
            );
        }
        return [$args, $needsChild];
    }

    /**
     * @param array<int,array{expr:string,needsChild:bool}> $specs
     * @return array{0:string[],1:string[]}
     */
    private function splitRelationArgSpecs(array $specs, int $counter): array
    {
        $setup = [];
        $args = [];
        $index = 0;
        foreach ($specs as $spec) {
            if ($spec['needsChild']) {
                $args[] = $spec['expr'];
                continue;
            }
            $var = '$__arg' . $counter . '_' . $index;
            $index++;
            $setup[] = "{$var} = {$spec['expr']};";
            $args[] = $var;
        }
        return [$setup, $args];
    }

    /**
     * @param array<string,string> $extraArgs
     * @return string[]
     */
    private function renderStatementArgs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $entityVar,
        array $extraArgs = []
    ): array {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            throw new \RuntimeException(
                "CRUD graph requires interface method for statement '{$statement->getId()}'"
            );
        }
        $paramOrder = $statement->getParamOrder();
        $entityClass = $this->normalizeClassName($resultMap->getType());
        $paramTypes = [];
        foreach ($method->getParameters() as $param) {
            $paramTypes[$param->getName()] = $param->getType();
        }

        $entityParam = null;
        foreach ($paramOrder as $name) {
            $type = $paramTypes[$name] ?? null;
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $this->normalizeClassName($type->getName());
                if ($typeName === $entityClass) {
                    if ($entityParam !== null) {
                        throw new \RuntimeException(
                            "Multiple entity params in statement '{$statement->getId()}'"
                        );
                    }
                    $entityParam = $name;
                } else {
                    throw new \RuntimeException(
                        "Unsupported param type '{$type->getName()}' in statement '{$statement->getId()}'"
                    );
                }
            }
        }

        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = WriteMapColumnPlanner::properties($mapper, $writeMap);
        $writeMapMatches = false;
        if ($writeMap !== null) {
            $writeMapMatches = $this->normalizeClassName($writeMap->getType()) === $entityClass;
        }

        $fieldProps = $this->resultMapFieldProperties($resultMap);
        $args = [];
        foreach ($paramOrder as $name) {
            if (array_key_exists($name, $extraArgs)) {
                $args[] = $extraArgs[$name];
                continue;
            }
            if ($name === $entityParam) {
                $args[] = $entityVar;
                continue;
            }
            if (isset($fieldProps[$name])) {
                $args[] = $this->renderReadExpr($mapper, $resultMap, $entityVar, $name);
                continue;
            }
            if ($writeMapMatches && isset($writeMapColumns[$name])) {
                $prop = $writeMapColumns[$name];
                $args[] = $this->renderReadExpr($mapper, $resultMap, $entityVar, $prop);
                continue;
            }
            throw new \RuntimeException(
                "Cannot map param '{$name}' for statement '{$statement->getId()}'"
            );
        }
        return $args;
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

    private function renderSnapshotReadExpr(string $property, string $column, string $snapshotVar): ?string
    {
        $candidates = [];
        if ($property !== '' && !str_contains($property, '.')) {
            $candidates[] = $property;
        }
        if ($column !== '' && !in_array($column, $candidates, true)) {
            $candidates[] = $column;
        }
        if ($candidates === []) {
            return null;
        }

        $expr = 'null';
        for ($idx = count($candidates) - 1; $idx >= 0; $idx--) {
            $keyExpr = var_export($candidates[$idx], true);
            $expr = "(is_array({$snapshotVar}) && array_key_exists({$keyExpr}, {$snapshotVar}) ? {$snapshotVar}[{$keyExpr}] : {$expr})";
        }

        return $expr;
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
        $usage = $resultMap->getCacheUsage();
        $setup = [];
        $action = ["\$this->l2EntityCacheEvict({$identityTypeLiteral}, {$keyExpr});"];
        $captureVars = [$keyExpr];

        if ($usage === ResultMapIr::CACHE_USAGE_READ_WRITE) {
            $refreshPlan = $this->entityCacheRefreshPlanner->plan($mapper, $resultMap);
            if ($refreshPlan !== null) {
                $argVars = [];
                foreach ($refreshPlan->paramPropertyMap as $idx => $entry) {
                    $argVar = '$__cacheArg' . $idx;
                    $setup[] = "{$argVar} = " . $this->renderReadExpr($mapper, $resultMap, $entityVar, $entry['property']) . ';';
                    $argVars[] = $argVar;
                }
                $argsList = $this->context->renderArgsListFromStrings($argVars);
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
        }

        return $this->l2CacheSyncRenderer->renderSyncAction($setup, $action, $captureVars, $writeClient);
    }

    /**
     * @return string[]
     */
    private function renderCollectionCacheSyncAfterWrite(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        ?string $writeClient,
        string $mutationKind,
        ?string $entityVar = null,
        bool $useKeyEviction = false,
        ?string $entitySnapshotVar = null,
        ?string $fieldsVar = null,
    ): array {
        [$setup, $action] = $this->renderCollectionCacheSyncAfterWriteParts(
            $mapper,
            $resultMap,
            $writeClient,
            $mutationKind,
            $entityVar,
            $useKeyEviction,
            $entitySnapshotVar,
            $fieldsVar,
        );

        return array_merge($setup, $action);
    }

    /**
     * @return array{0:string[],1:string[]}
     */
    private function renderCollectionCacheSyncAfterWriteParts(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        ?string $writeClient,
        string $mutationKind,
        ?string $entityVar = null,
        bool $useKeyEviction = false,
        ?string $entitySnapshotVar = null,
        ?string $fieldsVar = null,
    ): array {
        $normalizedType = ltrim($resultMap->getType(), '\\');
        $ownerRelations = $this->collectionCachePlanner->buildOwnerRelationIdsByType($mapper);
        $targetRelations = $this->collectionCachePlanner->buildTargetRelationIdsByType($mapper);

        $setup = [];
        $action = [];
        $captureVars = [];

        if (($ownerRelations[$normalizedType] ?? []) !== []) {
            if ($entityVar !== null && $useKeyEviction) {
                [$ownerSetup, $ownerAction, $ownerCaptureVars] = $this->renderCollectionCacheOwnerEvictionActions(
                    $mapper,
                    $resultMap,
                    $entityVar,
                    $mutationKind,
                    $entitySnapshotVar,
                    $fieldsVar,
                );
                $setup = array_merge($setup, $ownerSetup);
                $action = array_merge($action, $ownerAction);
                $captureVars = array_merge($captureVars, $ownerCaptureVars);
            } else {
                throw new \RuntimeException(
                    "Cached collection owner type '{$normalizedType}' requires deterministic write-graph key eviction context."
                );
            }
        }

        if (($targetRelations[$normalizedType] ?? []) !== []) {
            if ($entityVar !== null && $useKeyEviction) {
                [$targetSetup, $targetAction, $targetCaptureVars] = $this->renderCollectionCacheTargetEvictionActions(
                    $mapper,
                    $resultMap,
                    $entityVar,
                    $mutationKind,
                    $entitySnapshotVar,
                    $fieldsVar,
                );
                $setup = array_merge($setup, $targetSetup);
                $action = array_merge($action, $targetAction);
                $captureVars = array_merge($captureVars, $targetCaptureVars);
            } else {
                throw new \RuntimeException(
                    "Cached collection target type '{$normalizedType}' requires deterministic write-graph key eviction context."
                );
            }
        }

        if ($action === []) {
            return [[], []];
        }

        $captureVars = array_values(array_unique($captureVars));
        return [
            $setup,
            $this->l2CacheSyncRenderer->renderSyncAction([], $action, $captureVars, $writeClient),
        ];
    }

    /**
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderCollectionCacheOwnerEvictionActions(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $mutationKind,
        ?string $ownerSnapshotVar = null,
        ?string $fieldsVar = null,
    ): array {
        $normalizedType = ltrim($resultMap->getType(), '\\');
        $setup = [];
        $action = [];
        $captureVars = [];
        $counter = 0;

        if ($ownerSnapshotVar !== null) {
            $captureVars[] = $ownerSnapshotVar;
        }

        foreach ($this->collectionCachePlanner->buildRelationConfigs($mapper) as $relationId => $config) {
            if ($config['ownerType'] !== $normalizedType) {
                continue;
            }

            $counter++;
            $relationIdLiteral = var_export($relationId, true);
            $paramOrder = $config['paramOrder'];
            $paramColumns = $config['paramColumns'];
            $ownerProperties = $config['ownerProperties'];
            $ownerLookup = $config['ownerLookup'];
            if ($paramOrder === [] || !is_array($ownerProperties) || count($paramColumns) !== count($paramOrder)) {
                $this->failCollectionCacheMutation($relationId, 'write-graph owner relation config');
            }

            // Planner discovers WHERE tokens; renderer resolves to expressions
            $whereOldKeyPlan = $ownerSnapshotVar !== null
                ? $this->mutationPlanner->planWriteGraphWhereOldRecovery($mapper, $resultMap, $paramOrder, $paramColumns, $ownerProperties)
                : null;
            $whereOldResolved = $whereOldKeyPlan !== null
                ? $this->resolveWriteGraphWhereOldArgVars(
                    $whereOldKeyPlan, $mapper, $resultMap, $entityVar,
                    $paramOrder, $counter, '$__colCacheOwnerWhereArg',
                )
                : null;
            $lookupOldKeyPlan = $ownerSnapshotVar !== null
                ? $this->mutationPlanner->planLookupOldRecovery($mapper, null, $resultMap, $paramOrder, $paramColumns, $ownerProperties, $ownerLookup)
                : null;
            $lookupOldResolved = $lookupOldKeyPlan !== null
                ? $this->resolveWriteGraphLookupOldArgVars($lookupOldKeyPlan, $mapper, $resultMap, $entityVar, $paramOrder, $counter)
                : null;

            // Planner decides the emission path
            $plan = $this->mutationPlanner->planWriteGraphEmission(
                $mapper, $resultMap, $config,
                $ownerSnapshotVar !== null,
                $whereOldResolved !== null,
                $lookupOldResolved !== null,
                CrudSide::OWNER,
                $mutationKind,
                $fieldsVar,
            );
            $currentKeyStableExpr = $this->buildStableExprFromPlan($plan, $fieldsVar);

            // Materialize current arg vars
            $argVars = [];
            $oldArgVars = [];
            $invalid = false;
            foreach ($paramOrder as $idx => $paramName) {
                $property = $ownerProperties[$paramName] ?? null;
                if (!is_string($property) || $property === '') {
                    $invalid = true;
                    break;
                }

                $argVar = '$__colCacheArg' . $counter . '_' . $idx;
                $setup[] = "{$argVar} = " . $this->renderReadExpr($mapper, $resultMap, $entityVar, $property) . ';';
                $captureVars[] = $argVar;
                $argVars[$paramName] = $argVar;

                if ($ownerSnapshotVar !== null) {
                    $column = $paramColumns[$paramName] ?? null;
                    if (!is_string($column) || $column === '') {
                        $invalid = true;
                        break;
                    }
                    $snapshotExpr = $this->renderSnapshotReadExpr($property, $column, $ownerSnapshotVar);
                    if ($snapshotExpr === null) {
                        $invalid = true;
                        break;
                    }
                    $oldArgVar = '$__colCacheOldArg' . $counter . '_' . $idx;
                    $setup[] = "{$oldArgVar} = {$snapshotExpr};";
                    $captureVars[] = $oldArgVar;
                    $oldArgVars[$paramName] = $oldArgVar;
                }
            }

            if ($invalid) {
                $this->failCollectionCacheMutation($relationId, 'write-graph owner key materialization');
            }

            // Emit based on planner's decision
            match ($plan->path) {
                WriteGraphEmissionPath::NO_SNAPSHOT_EVICT_CURRENT => (function () use (
                    &$setup, &$action, $currentKeyStableExpr, $relationIdLiteral, $paramOrder, $argVars, $counter,
                ): void {
                    $setup = array_merge($setup, $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral));
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                            $relationIdLiteral, $paramOrder, $argVars, $counter,
                        ),
                    );
                })(),

                WriteGraphEmissionPath::SNAPSHOT_MISS_WHERE_DUAL => (function () use (
                    &$setup, &$action, &$captureVars, $whereOldResolved,
                    $ownerSnapshotVar, $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter,
                ): void {
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action[] = "if (!is_array({$ownerSnapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $argVars, $whereOldArgVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '}';
                })(),

                WriteGraphEmissionPath::SNAPSHOT_MISS_LOOKUP_DUAL => (function () use (
                    &$setup, &$action, &$captureVars, $lookupOldResolved,
                    $ownerSnapshotVar, $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter,
                ): void {
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action[] = "if (!is_array({$ownerSnapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $argVars, $lookupOldArgVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '}';
                })(),

                WriteGraphEmissionPath::SNAPSHOT_MISS_GUARDED => (function () use (
                    &$setup, &$action, $currentKeyStableExpr,
                    $ownerSnapshotVar, $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter,
                ): void {
                    $setup = array_merge(
                        $setup,
                        $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral, $ownerSnapshotVar),
                    );
                    $action[] = "if (!is_array({$ownerSnapshotVar})) {";
                    foreach ($this->renderGuardedCurrentKeyAction(
                        $currentKeyStableExpr, $relationIdLiteral, $paramOrder, $argVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '}';
                })(),

                WriteGraphEmissionPath::FAIL => $this->failCollectionCacheMutation(
                    $relationId, 'write-graph owner eviction',
                ),

                default => $this->failCollectionCacheMutation(
                    $relationId, 'write-graph owner unexpected path ' . $plan->path->value,
                ),
            };
        }

        return [$setup, $action, $captureVars];
    }


    /**
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderCollectionCacheTargetEvictionActions(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $mutationKind,
        ?string $entitySnapshotVar = null,
        ?string $fieldsVar = null,
    ): array {
        $normalizedType = ltrim($resultMap->getType(), '\\');
        $setup = [];
        $action = [];
        $captureVars = [];
        $counter = 1000;

        if ($entitySnapshotVar !== null) {
            $captureVars[] = $entitySnapshotVar;
        }

        foreach ($this->collectionCachePlanner->buildRelationConfigs($mapper) as $relationId => $config) {
            if ($config['targetType'] !== $normalizedType) {
                continue;
            }

            $counter++;
            $relationIdLiteral = var_export($relationId, true);
            $paramOrder = $config['paramOrder'];
            $paramColumns = $config['paramColumns'];
            $targetProperties = $config['targetProperties'];
            $targetLookup = $config['targetLookup'];
            if ($paramOrder === [] || !is_array($targetProperties) || count($paramColumns) !== count($paramOrder)) {
                $this->failCollectionCacheMutation($relationId, 'write-graph target relation config');
            }

            // Planner discovers WHERE tokens; renderer resolves to expressions
            $whereOldResolved = null;
            $lookupOldResolved = null;
            $lookupOldKeyPlan = $this->mutationPlanner->planLookupOldRecovery(
                $mapper, null, $resultMap, $paramOrder, $paramColumns, $targetProperties, $targetLookup,
            );
            if ($entitySnapshotVar !== null) {
                $whereOldKeyPlan = $this->mutationPlanner->planWriteGraphWhereOldRecovery($mapper, $resultMap, $paramOrder, $paramColumns, $targetProperties);
                $whereOldResolved = $whereOldKeyPlan !== null
                    ? $this->resolveWriteGraphWhereOldArgVars(
                        $whereOldKeyPlan, $mapper, $resultMap, $entityVar,
                        $paramOrder, $counter, '$__colCacheTargetWhereArg',
                    )
                    : null;
                $lookupOldResolved = $lookupOldKeyPlan !== null
                    ? $this->resolveWriteGraphLookupOldArgVars($lookupOldKeyPlan, $mapper, $resultMap, $entityVar, $paramOrder, $counter)
                    : null;
            } elseif ($mutationKind === StatementIr::KIND_DELETE) {
                $lookupOldResolved = $lookupOldKeyPlan !== null
                    ? $this->resolveWriteGraphLookupOldArgVars($lookupOldKeyPlan, $mapper, $resultMap, $entityVar, $paramOrder, $counter)
                    : null;
            }

            // Planner decides the emission path
            $plan = $this->mutationPlanner->planWriteGraphEmission(
                $mapper, $resultMap, $config,
                $entitySnapshotVar !== null,
                $whereOldResolved !== null,
                $lookupOldResolved !== null,
                CrudSide::TARGET,
                $mutationKind,
                $fieldsVar,
            );
            $currentKeyStableExpr = $this->buildStableExprFromPlan($plan, $fieldsVar);

            // Materialize current arg vars
            $argVars = [];
            $oldArgVars = [];
            $invalid = false;
            foreach ($paramOrder as $idx => $paramName) {
                $property = $targetProperties[$paramName] ?? null;
                if (!is_string($property) || $property === '') {
                    $invalid = true;
                    break;
                }

                $argVar = '$__colCacheTargetArg' . $counter . '_' . $idx;
                $setup[] = "{$argVar} = " . $this->renderReadExpr($mapper, $resultMap, $entityVar, $property) . ';';
                $captureVars[] = $argVar;
                $argVars[$paramName] = $argVar;

                if ($entitySnapshotVar !== null) {
                    $column = $paramColumns[$paramName] ?? null;
                    if (!is_string($column) || $column === '') {
                        $invalid = true;
                        break;
                    }
                    $snapshotExpr = $this->renderSnapshotReadExpr($property, $column, $entitySnapshotVar);
                    if ($snapshotExpr === null) {
                        $invalid = true;
                        break;
                    }
                    $oldArgVar = '$__colCacheTargetOldArg' . $counter . '_' . $idx;
                    $setup[] = "{$oldArgVar} = {$snapshotExpr};";
                    $captureVars[] = $oldArgVar;
                    $oldArgVars[$paramName] = $oldArgVar;
                }
            }

            if ($invalid) {
                $this->failCollectionCacheMutation($relationId, 'write-graph target key materialization');
            }

            // Emit based on planner's decision
            match ($plan->path) {
                WriteGraphEmissionPath::NO_SNAPSHOT_DELETE_LOOKUP_DUAL => (function () use (
                    &$setup, &$action, &$captureVars, $lookupOldResolved,
                    $relationIdLiteral, $paramOrder, $argVars, $counter,
                ): void {
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral, $paramOrder, $argVars, $lookupOldArgVars, $counter,
                        ),
                    );
                })(),

                WriteGraphEmissionPath::NO_SNAPSHOT_EVICT_CURRENT => (function () use (
                    &$setup, &$action, $currentKeyStableExpr, $relationIdLiteral, $paramOrder, $argVars, $counter,
                ): void {
                    $setup = array_merge($setup, $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral));
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                            $relationIdLiteral, $paramOrder, $argVars, $counter,
                        ),
                    );
                })(),

                WriteGraphEmissionPath::SNAPSHOT_MISS_WHERE_DUAL => (function () use (
                    &$setup, &$action, &$captureVars, $whereOldResolved,
                    $entitySnapshotVar, $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter,
                ): void {
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action[] = "if (!is_array({$entitySnapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $argVars, $whereOldArgVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '}';
                })(),

                WriteGraphEmissionPath::SNAPSHOT_MISS_LOOKUP_DUAL => (function () use (
                    &$setup, &$action, &$captureVars, $lookupOldResolved,
                    $entitySnapshotVar, $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter,
                ): void {
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action[] = "if (!is_array({$entitySnapshotVar})) {";
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $argVars, $lookupOldArgVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '}';
                })(),

                WriteGraphEmissionPath::SNAPSHOT_MISS_GUARDED => (function () use (
                    &$setup, &$action, $currentKeyStableExpr,
                    $entitySnapshotVar, $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter,
                ): void {
                    $setup = array_merge(
                        $setup,
                        $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral, $entitySnapshotVar),
                    );
                    $action[] = "if (!is_array({$entitySnapshotVar})) {";
                    foreach ($this->renderGuardedCurrentKeyAction(
                        $currentKeyStableExpr, $relationIdLiteral, $paramOrder, $argVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral, $paramOrder, $argVars, $oldArgVars, $counter, 4,
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '}';
                })(),

                WriteGraphEmissionPath::FAIL => $this->failCollectionCacheMutation(
                    $relationId, 'write-graph target eviction',
                ),
            };
        }

        return [$setup, $action, $captureVars];
    }

    private function buildStableExprFromPlan(WriteGraphEvictionPlan $plan, ?string $fieldsVar): ?string
    {
        return match ($plan->currentKeyMode) {
            CurrentKeyMode::STABLE => 'true',
            CurrentKeyMode::UNAVAILABLE => null,
            CurrentKeyMode::GUARDED => (function () use ($plan, $fieldsVar): string {
                if ($plan->guardFields === null || $plan->guardFields === [] || $fieldsVar === null) {
                    throw new \RuntimeException(
                        'GUARDED currentKeyMode requires non-empty guardFields and fieldsVar — planner/renderer wiring error.'
                    );
                }
                return implode(' && ', array_map(
                    static fn(string $name): string => '!array_key_exists(' . var_export($name, true) . ', ' . $fieldsVar . ')',
                    $plan->guardFields,
                ));
            })(),
        };
    }

    /**
     * Materialize lookup old-key arg vars from a planner-validated plan.
     *
     * The planner owns lookup discovery semantics (config validation,
     * id-column mapping, row-candidate selection). This method only
     * emits PHP code from the plan.
     *
     * @param string[] $paramOrder
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveWriteGraphLookupOldArgVars(
        LookupOldKeyPlan $plan,
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        array $paramOrder,
        int $counter,
    ): ?array {
        $setup = [];
        $captureVars = [];
        $lookupArgVars = [];

        foreach ($plan->lookupArgs as $idx => $arg) {
            $lookupArgVar = '$__targetLookupArg' . $counter . '_' . $idx;
            $setup[] = "{$lookupArgVar} = " . $this->renderReadExpr($mapper, $resultMap, $entityVar, $arg['property']) . ';';
            $captureVars[] = $lookupArgVar;
            $lookupArgVars[] = $lookupArgVar;
        }

        $lookupHasNullVar = '$__targetLookupHasNull' . $counter;
        $lookupRowsVar = '$__targetLookupRows' . $counter;
        $lookupRowVar = '$__targetLookupRow' . $counter;
        $setup[] = "{$lookupHasNullVar} = false;";
        foreach ($lookupArgVars as $lookupArgVar) {
            $setup[] = "if ({$lookupArgVar} === null) {";
            $setup[] = "    {$lookupHasNullVar} = true;";
            $setup[] = '}';
        }
        $setup[] = "{$lookupRowVar} = null;";
        $setup[] = "if (!{$lookupHasNullVar}) {";
        $setup[] = "    {$lookupRowsVar} = \$this->dataAccess->{$plan->statementId}(" . implode(', ', $lookupArgVars) . ');';
        $setup[] = "    {$lookupRowVar} = is_array({$lookupRowsVar}) ? ({$lookupRowsVar}[0] ?? null) : null;";
        $setup[] = '}';

        $argVars = [];
        foreach ($paramOrder as $idx => $paramName) {
            $candidates = $plan->rowCandidates[$paramName] ?? null;
            if ($candidates === null || $candidates === []) {
                return null;
            }

            $argVar = '$__colCacheTargetLookupOldArg' . $counter . '_' . $idx;
            $setup[] = "{$argVar} = " . $this->renderLookupRowValueExpr($lookupRowVar, $candidates) . ';';
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    /**
     * @param string[] $candidates ordered column candidates (from planner)
     */
    private function renderLookupRowValueExpr(string $lookupRowVar, array $candidates): string
    {
        $expr = 'null';
        foreach (array_reverse($candidates) as $candidate) {
            $candidateLiteral = var_export($candidate, true);
            $expr = "is_array({$lookupRowVar}) && array_key_exists({$candidateLiteral}, {$lookupRowVar}) ? {$lookupRowVar}[{$candidateLiteral}] : ({$expr})";
        }

        return $expr;
    }

    /**
     * Resolve planner-selected WHERE tokens to PHP expressions and build arg vars.
     *
     * The planner owns token discovery and filtering. This method only
     * resolves tokens to expressions and checks expr-level ambiguity
     * (count !== 1 unique exprs → null).
     *
     * @param string[] $paramOrder
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveWriteGraphWhereOldArgVars(
        WhereOldKeyPlan $plan,
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        array $paramOrder,
        int $counter,
        string $varPrefix = '$__colCacheTargetWhereArg',
    ): ?array {
        $setup = [];
        $argVars = [];
        $captureVars = [];

        foreach ($paramOrder as $idx => $paramName) {
            $tuples = $plan->paramTokens[$paramName] ?? [];
            if ($tuples === []) {
                return null;
            }

            $exprs = [];
            foreach ($tuples as $tuple) {
                $statement = $mapper->getStatement($tuple['statementId']);
                if ($statement === null) {
                    continue;
                }
                $expr = $this->resolveEntityWhereTokenExpr($mapper, $statement, $resultMap, $entityVar, $tuple['token']);
                if ($expr !== null) {
                    $exprs[$expr] = true;
                }
            }

            if ($exprs === [] || count($exprs) !== 1) {
                return null;
            }

            $expr = array_key_first($exprs);
            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = {$expr};";
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }


    private function resolveEntityWhereTokenExpr(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $entityVar,
        string $token
    ): ?string {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            return null;
        }

        $entityParam = null;
        $entityClass = $this->normalizeClassName($resultMap->getType());
        foreach ($method->getParameters() as $param) {
            $type = $param->getType();
            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }
            if ($this->normalizeClassName($type->getName()) !== $entityClass) {
                continue;
            }
            $entityParam = $param->getName();
            break;
        }
        if ($entityParam === null) {
            return null;
        }

        $root = $this->context->rootParamName($token);
        if ($root === $token) {
            if ($resultMap->findField($token) !== null) {
                return $this->renderReadExpr($mapper, $resultMap, $entityVar, $token);
            }

            $writeMap = $this->resolveWriteMap($mapper, $statement);
            if ($writeMap === null || $this->normalizeClassName($writeMap->getType()) !== $entityClass) {
                return null;
            }

            $writeMapColumns = WriteMapColumnPlanner::properties($mapper, $writeMap);
            $property = WriteMapPropertyMatcher::propertyForToken($writeMapColumns, $token);
            if (!is_string($property) || $property === '') {
                return null;
            }

            return $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
        }

        if ($root !== $entityParam) {
            return null;
        }

        $property = substr($token, strlen($root) + 1);
        if ($property === '') {
            return null;
        }

        $property = ResultMapTokenPropertyResolver::normalizeOrOriginal(
            $resultMap,
            WriteMapColumnPlanner::properties($mapper, $this->resolveWriteMap($mapper, $statement)),
            $property
        );
        if ($property === null) {
            return null;
        }

        return $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
    }

    private function relationIdFromLiteral(string $relationIdLiteral): string
    {
        return stripslashes(trim($relationIdLiteral, "'"));
    }

    /**
     * @return string[]
     */
    private function renderDynamicFieldsMutationGuardSetup(
        ?string $stableExpr,
        string $relationIdLiteral,
        ?string $snapshotVar = null
    ): array {
        if ($stableExpr === null || $stableExpr === 'true') {
            return [];
        }

        $relationId = $this->relationIdFromLiteral($relationIdLiteral);
        $message = var_export(
            "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.",
            true
        );

        if ($snapshotVar !== null) {
            return [
                "if (!is_array({$snapshotVar}) && !({$stableExpr})) {",
                "    throw new \\RuntimeException({$message});",
                '}',
            ];
        }

        return [
            "if (!({$stableExpr})) {",
            "    throw new \\RuntimeException({$message});",
            '}',
        ];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderGuardedCurrentKeyAction(
        string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        if ($stableExpr === 'true') {
            return $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                $relationIdLiteral,
                $paramOrder,
                $argVars,
                $counter,
                $indent
            );
        }

        $lines = [];
        $pad = str_repeat(' ', $indent);
        $runtimeIndent = $indent + 4;
        $runtimePad = str_repeat(' ', $runtimeIndent);
        $relationId = $this->relationIdFromLiteral($relationIdLiteral);

        $lines[] = "{$pad}if ({$stableExpr}) {";
        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $runtimeIndent
        ) as $line) {
            $lines[] = $line;
        }
        $lines[] = "{$pad}} else {";
        $lines[] = "{$runtimePad}throw new \\RuntimeException(" . var_export(
            "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.",
            true
        ) . ');';
        $lines[] = "{$pad}}";

        return $lines;
    }

    private function failCollectionCacheMutation(string $relationId, string $context): never
    {
        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic collection-key invalidation for {$context}."
        );
    }

    /**
     * @param StatementIr[] $statements
     */
    private function resolveWriteClient(array $statements): ?string
    {
        if ($statements === []) {
            return null;
        }

        $client = null;
        foreach ($statements as $statement) {
            $next = $statement->getClient();
            if ($client === null) {
                $client = $next;
                continue;
            }
            if ($client !== $next) {
                return null;
            }
        }

        return $client;
    }

    private function transactionExpr(?string $client): string
    {
        return $client === null
            ? 'null'
            : '$this->dataAccess->transactionExecutor(' . var_export($client, true) . ')';
    }

    /**
     * @return array<string, bool>
     */
    private function resultMapFieldProperties(ResultMapIr $resultMap): array
    {
        $props = [];
        foreach ($resultMap->getFields() as $field) {
            $props[$field->getProperty()] = true;
        }
        return $props;
    }

    private function usesOwnerCollectionCache(MapperIr $mapper, ResultMapIr $resultMap): bool
    {
        $ownerRelations = $this->collectionCachePlanner->buildOwnerRelationIdsByType($mapper);
        return ($ownerRelations[ltrim($resultMap->getType(), '\\')] ?? []) !== [];
    }

    private function usesTargetCollectionCache(MapperIr $mapper, ResultMapIr $resultMap): bool
    {
        $targetRelations = $this->collectionCachePlanner->buildTargetRelationIdsByType($mapper);
        return ($targetRelations[ltrim($resultMap->getType(), '\\')] ?? []) !== [];
    }

    private function resolveWriteMap(MapperIr $mapper, StatementIr $statement): ?WriteMapIr
    {
        $writeMapId = $statement->getWriteMapId();
        if ($writeMapId === null) {
            return null;
        }
        return $mapper->getWriteMap($writeMapId);
    }

    private function requireStatement(MapperIr $mapper, string $id, string $kind): StatementIr
    {
        $statement = $mapper->getStatement($id);
        if ($statement === null) {
            throw new \RuntimeException("Missing statement '{$id}'");
        }
        if ($statement->getKind() !== $kind) {
            throw new \RuntimeException("Statement '{$id}' must be <{$kind}>");
        }
        return $statement;
    }

    private function requireDetachStatement(MapperIr $mapper, string $id): StatementIr
    {
        $statement = $mapper->getStatement($id);
        if ($statement === null) {
            throw new \RuntimeException("Missing statement '{$id}'");
        }
        $kind = $statement->getKind();
        if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
            throw new \RuntimeException("Detach statement '{$id}' must be <update> or <delete>");
        }
        return $statement;
    }

    private function normalizeClassName(string $name): string
    {
        return ltrim($name, '\\');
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

    /** @param array<string, UpdateFieldPlan> $plans */
    private function renderInterfaceSupportsFieldUpdate(MapperIr $mapper, array $plans): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $updateIds = $resultMap->getUpdateIds();
            if ($updateIds === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $supported = $plans[$resultMap->getId()]->fullOnlyStatement === null ? 'true' : 'false';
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

    /** @param array<string, UpdateFieldPlan> $plans */
    private function renderInterfaceUpdateFieldsAllowlistUnified(MapperIr $mapper, array $plans): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $updateIds = $resultMap->getUpdateIds();
            if ($updateIds === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $literal = $this->renderFieldMask($plans[$resultMap->getId()]->allowlist);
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
