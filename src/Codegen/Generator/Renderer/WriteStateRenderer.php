<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\Planner\CrudSide;
use Archetype\Codegen\Generator\Planner\LookupOldKeyPlan;
use Archetype\Codegen\Generator\Planner\MapperWritePlan;
use Archetype\Codegen\Generator\Planner\WriteGraphEmissionPath;
use Archetype\Codegen\Generator\Planner\WriteGraphEvictionPlan;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

/**
 * @internal Shared identity checks, snapshot updates and cache effects for one mapper.
 * @phpstan-import-type ResolvedKey from L2CacheSyncRenderer
 */
final class WriteStateRenderer
{
    private int $embeddableCounter = 0;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly MapperWritePlan $plan,
        private readonly L2CacheSyncRenderer $l2CacheSyncRenderer,
    ) {}

    /** @return string[] */
    public function renderStoredIdentity(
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
    public function renderIdentityEviction(ResultMapIr $map, ?string $client, ?string $key = '$__key'): array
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
    public function renderWriteIdentity(MapperIr $mapper, ResultMapIr $map, string $entity, bool $forUpdate = false): array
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
    public function renderWriteKeyCheck(MapperIr $mapper, ResultMapIr $map): array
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
    public function renderNextStatementCheck(ResultMapIr $map): array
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

    /** @param array<string, true> $fields */
    public function renderFieldMask(array $fields): string
    {
        $items = [];
        foreach ($fields as $field => $_) {
            $items[] = var_export($field, true) . ' => true';
        }
        return '[' . implode(', ', $items) . ']';
    }

    public function renderReadExpr(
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

    /** @return string[] */
    public function renderUpdateCacheSync(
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

        $refreshPlan = $this->plan->operations[$resultMap->getId()]->refresh;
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
    public function renderCollectionEvictions(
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

    public function transactionExpr(?string $client): string
    {
        return $client === null
            ? 'null'
            : '$this->dataAccess->transactionExecutor(' . var_export($client, true) . ')';
    }
}
