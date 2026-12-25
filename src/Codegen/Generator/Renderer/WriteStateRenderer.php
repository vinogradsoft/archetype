<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Planning\DirectWritePlan;
use Archetype\Codegen\Planning\MapperWritePlan;
use Archetype\Codegen\Planning\SingleRowUpdatePlan;
use Archetype\Codegen\Planning\SnapshotAction;
use Archetype\Codegen\Planning\UpdateFieldPlan;
use Archetype\Codegen\Planning\WriteOperationPlan;

/**
 * @internal Identity checks, snapshot updates and cache effects for one write method.
 */
final class WriteStateRenderer
{
    private readonly MappedPathRenderer $paths;
    private ?CollectionMutationRenderer $collections = null;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly MappedStateRenderer $access,
        private readonly MapperWritePlan $plan,
        private readonly L2CacheSyncRenderer $l2CacheSyncRenderer,
        public readonly MethodScope $scope,
    ) {
        $this->paths = new MappedPathRenderer($access, $scope);
    }

    public function forClosure(string ...$parameters): self
    {
        return new self(
            $this->context, $this->access, $this->plan, $this->l2CacheSyncRenderer, new MethodScope($parameters),
        );
    }

    public function collections(): CollectionMutationRenderer
    {
        return $this->collections ??= new CollectionMutationRenderer(
            $this->context, $this->access, $this->l2CacheSyncRenderer, $this->scope,
        );
    }

    /** @return list<string> Resolve the actual connection once, before the first write. */
    public function prepareWrite(string $executor, bool $publish, string $role = '__tx'): array
    {
        $tx = $this->scope->local($role);
        $assign = $publish ? $this->scope->local('__cacheTx') . ' = ' : '';
        return [
            "{$tx} = {$executor};",
            "{$assign}\\Archetype\\Database\\TransactionScope::activeHooks({$tx});",
        ];
    }

    /**
     * Property reads between choosing a writer and entering DataAccess must
     * leave the original transaction or savepoint in place.
     * @param string[] $setup
     * @return string[]
     */
    public static function guardSetup(MethodScope $scope, string $executor, array $setup, ?string $when = null): array
    {
        $guard = $scope->fresh('__preparationScope');
        $writer = $scope->fresh('__preparationWriter');
        $capture = "{$guard} = \\Archetype\\Database\\TransactionScope::captureId({$writer} = {$executor});";
        $check = "\\Archetype\\Database\\TransactionScope::assertId({$writer}, {$guard});";
        if ($when !== null) {
            $capture = "if ({$when}) { {$capture} }";
            $check = "if ({$when}) { {$check} }";
        }
        return [$capture, ...$setup, $check];
    }

    /** @return string[] Invalidate only after a positive row count. */
    public function renderUpsert(DirectWritePlan $plan): array
    {
        $tx = $this->scope->local('__tx');
        $lines = ["if (\$this->context->needsWriteInvalidation({$tx})) {"];
        $bound = $this->scope->local('__bound');
        foreach ($plan->entityKeys as $type => $keys) {
            $parts = array_map(static fn(string $name) => "{$bound}['{$name}']", $keys ?? []);
            $key = $this->context->renderKeyExpr($parts);
            $literal = var_export($type, true);
            $lines[] = "    \$this->context->invalidateWrite({$literal}, {$key}, {$tx});";
        }
        $lines[] = '}';
        return $lines;
    }

    /** @return string[] */
    public function renderStoredIdentity(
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
        $writer = $map->hasCache() ? ', $this' : '';
        $lines[] = "\$this->context->entityCaches?->evictAfterCommit({$type}, \$__key, \$__tx{$writer});";
        if ($map->hasCache()) {
            array_push($lines, ...$this->renderEntityCacheSyncAfterWrite($map, $client, '$entity', '$__key'));
        }
        return $lines;
    }

    public function renderIdentityEviction(ResultMapIr $map, string $key = '$__key', string $tx = '$__tx'): string
    {
        $type = $this->context->identityTypeLiteral($map);
        return "\$this->context->invalidateWrite({$type}, {$key}, {$tx});";
    }

    /** @return list<string> */
    public function renderWriteIdentity(ResultMapIr $map, string $entity, bool $forUpdate = false): array
    {
        $lines = $this->renderManagedIdentity($map, $entity, $forUpdate);
        if ($forUpdate && $lines !== []) {
            $snapshot = $this->context->methods($map)->snapshot;
            $lines[] = "\$__writeSnapshot = \$this->{$snapshot}({$entity});";
        }
        return $lines;
    }

    /** @return list<string> */
    public function renderManagedIdentity(ResultMapIr $map, string $entity, bool $remember): array
    {
        $lines = $this->access->renderIdentityKeyLines($map, $entity, $this->scope);
        if ($lines !== []) {
            $type = $this->context->identityTypeLiteral($map);
            $target = $remember ? $this->scope->local('__managed') . ' = ' : '';
            $key = $this->scope->local('__key');
            $lines[] = "{$target}\$this->identityStore->managedForWrite({$type}, {$key}, {$entity});";
        }
        return $lines;
    }

    /** @return list<string> */
    public function renderWriteKeyCheck(ResultMapIr $map, string $entity = '$entity'): array
    {
        if ($map->getIdProperties() === []) {
            return [];
        }
        $changed = $this->keyChanged($map, $entity);
        return [
            "if ({$changed}) {",
            "    throw new \\RuntimeException('Entity identifier changed during write for ' . {$entity}::class);",
            '}',
        ];
    }

    private function keyChanged(ResultMapIr $map, string $entity): string
    {
        $parts = [];
        foreach ($map->getIdProperties() as $property) {
            $parts[] = $this->access->renderIdentityRead($map, $entity, $property);
        }
        $key = $this->scope->local('__key');
        $current = $this->scope->local('__currentKey');
        $first = $this->scope->local('__keyPart0');
        // Re-encode a scalar only when its raw value changed (e.g. int to numeric string).
        $changed = count($parts) === 1 ? "({$current} = {$parts[0]}) !== {$first} && " : '';
        $value = count($parts) === 1 ? $current : '[' . implode(', ', $parts) . ']';
        return "{$changed}{$key} !== \\Archetype\\Mapper\\IdentityKey::encode({$value})";
    }

    /** Forward the binding output and the raw ID components in the mapper's identity order. */
    public function updateArguments(SingleRowUpdatePlan $plan): string
    {
        $parts = [$this->scope->local('__bound')];
        foreach ($plan->keyBindings as $i => $_) {
            $parts[] = $this->scope->local('__keyPart' . $i);
        }
        return implode(', ', $parts);
    }

    /** @return array{list<string>, string, list<string>} Setup, data access arguments and confirmation. */
    public function renderDirectUpdate(SingleRowUpdatePlan $plan, string $client, string $result): array
    {
        $entity = '$' . $plan->argument;
        $type = $this->context->identityTypeLiteral($plan->map);
        $before = $this->renderManagedIdentity($plan->map, $entity, true);
        $key = $this->scope->local('__key');
        $managed = $this->scope->local('__managed');
        $original = $this->scope->local('__original');
        $scope = $this->scope->local('__writeScope');
        $bound = $this->scope->local('__bound');
        $before[] = "{$original} = \$this->snapshotStore->get({$type}, {$key});";
        $before[] = "{$scope} = \$this->context->directWriteScope({$type}, {$key}, " . self::transactionExpr($client) . ');';
        $test = $this->keyChanged($plan->map, $entity);
        // A public caller may include arbitrary keys. Only the planned SET branches count.
        $selected = $plan->masked ? 'array_intersect_key(' . self::renderFieldMask($plan->fields) . ', $fields)' : null;
        [$snapshot, $mask] = self::boundSnapshot($plan, $bound, $selected);
        // Only graph calls may cover pending graph operations. A direct statement covers fields.
        $after = [
            '$this->context->completeUpdate(',
            "    {$type}, {$key}, {$managed} === {$entity} && {$original} !== null ? {$entity} : null,",
            "    {$result}['rowCount'], {$scope},",
            "    {$test},",
            "    {$snapshot}, {$mask},",
            ');',
        ];
        return [$before, $this->updateArguments($plan), $after];
    }

    /** @return array{string, string} Snapshot values and the actual write mask. */
    private static function boundSnapshot(SingleRowUpdatePlan $plan, string $bound, ?string $selected): array
    {
        $values = [];
        foreach ($plan->fields as $property => $binding) {
            $value = "{$bound}['{$binding}']";
            $values[] = "'{$property}' => " . ($selected !== null ? "{$value} ?? null" : $value);
        }
        return ['[' . implode(', ', $values) . ']', $selected ?? self::renderFieldMask($plan->fields)];
    }

    /** @return list<string> */
    public function renderNextStatementCheck(ResultMapIr $map): array
    {
        if ($map->getIdProperties() === []) {
            return [];
        }
        $snapshot = $this->context->methods($map)->snapshot;
        return [
            "if (\$__writeSnapshot !== \$this->{$snapshot}(\$entity)) {",
            "    throw new \\RuntimeException('Entity fields changed between write statements for ' . \$entity::class);",
            '}',
        ];
    }

    public static function requireLoaded(UpdateFieldPlan $plan): string
    {
        return '$this->snapshotStore->requireLoaded($entity, ' . self::renderFieldMask($plan->required) . ');';
    }

    /** @param array<string, mixed> $fields */
    public static function renderFieldMask(array $fields): string
    {
        $items = [];
        foreach ($fields as $field => $_) {
            $items[] = var_export($field, true) . ' => true';
        }
        return '[' . implode(', ', $items) . ']';
    }

    public function renderReadExpr(
        ResultMapIr $resultMap,
        string $entityVar,
        string $property
    ): string {
        return $this->paths->render($this->context->mapping->objects->path($resultMap, $property), $entityVar);
    }

    /** @return string[] */
    public function renderGraphUpdate(
        ResultMapIr $map,
        WriteOperationPlan $operation,
        bool $partial,
    ): array {
        $effect = $partial ? $operation->partialSnapshot : $operation->snapshot;
        if ($effect === SnapshotAction::NONE) {
            return [];
        }
        $type = $this->context->identityTypeLiteral($map);
        $plan = $operation->singleRow;
        if ($plan !== null) {
            $statement = var_export($operation->steps[0]->statementId, true);
            $changed = $this->keyChanged($map, '$entity');
            $bound = $this->scope->local('__bound');
            // The graph already filtered this mask. Share it with the queue and rollback capture.
            [$values, $written] = self::boundSnapshot($plan, $bound, $partial ? '$fields' : null);
            $lines = [
                'if ($this->context->acceptUpdate(',
                "    {$type}, \$__key, \$__managed, \$__affected,",
                "    {$changed}, \$__tx, {$statement},",
                ')) {',
                "    \$__writeSnapshot = {$values};",
                "    unset({$bound});",
            ];
        } else {
            $written = $effect === SnapshotAction::MERGE ? '$fields' : 'null';
            $lines = ['if ($__key !== null) {'];
        }
        foreach ($this->renderStoredIdentity($map, $operation->client, false, $written) as $line) {
            $lines[] = '    ' . $line;
        }
        if ($plan !== null && ($partial || $operation->evictions !== [])) {
            $lines[] = '} elseif ($__affected === 0) {';
            $lines[] = $partial ? '    return [];' : '    return;';
        }
        $lines[] = '}';
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderEntityCacheSyncAfterWrite(
        ResultMapIr $resultMap,
        ?string $client,
        string $entityVar,
        string $keyExpr,
    ): array {
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $setup = [];
        $action = ["\$this->l2EntityCacheEvict({$identityTypeLiteral}, {$keyExpr});"];
        $captureVars = [$keyExpr];

        $refreshPlan = $this->plan->operations[$resultMap->getId()]->refreshFor($client);
        if ($refreshPlan !== null) {
            $argVars = $normalize = [];
            foreach ($refreshPlan->arguments as $idx => $entry) {
                $argVar = $this->scope->fresh('__cacheArg' . $idx);
                $setup[] = "{$argVar} = " . $this->renderReadExpr($resultMap, $entityVar, $entry['property']) . ';';
                $argVars[] = $argVar;
                foreach (LookupRowRenderer::argument(
                    $entry['type'], $argVar, "throw new \\UnexpectedValueException('Invalid ID for cache refresh');",
                ) as $line) {
                    $normalize[] = '    ' . $line;
                }
            }
            $argsList = implode(', ', $argVars);
            $methodName = $refreshPlan->statementId;
            $sourceId = var_export($methodName, true);
            $valid = LookupRowRenderer::canHydrate($refreshPlan, '$__cacheRefreshRows', '$__cacheRefreshRow', $argVars);
            $action = [
                'try {',
                ...$normalize,
                // An earlier synchronization callback may already have opened another transaction.
                "    \$__cacheRefreshRows = \$__tx->getLevel() === 0 ? \$this->dataAccess->{$methodName}({$argsList}) : [];",
                '    $__cacheRefreshRow = $__cacheRefreshRows[0] ?? null;',
                "    if ({$valid}) {",
                "        \$this->l2EntityCacheStoreRow({$identityTypeLiteral}, {$keyExpr}, {$sourceId}, \$__cacheRefreshRow);",
                '    } else {',
                "        \$this->l2EntityCacheEvict({$identityTypeLiteral}, {$keyExpr});",
                '    }',
                '} catch (\\Throwable) {',
                "    \$this->l2EntityCacheEvict({$identityTypeLiteral}, {$keyExpr});",
                '}',
            ];
            $captureVars = [...$captureVars, ...$argVars, '$__tx'];
        }

        return [...$setup, ...$this->l2CacheSyncRenderer->renderSyncAction(
            [], $action, $captureVars, $this->scope->local('__cacheTx'),
        )];
    }

    public static function transactionExpr(string $client): string
    {
        return '$this->dataAccess->transactionExecutor(' . var_export($client, true) . ')';
    }
}
