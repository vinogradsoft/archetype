<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\Planner\CrudEmissionPath;
use Archetype\Codegen\Generator\Planner\CrudEmissionPlan;
use Archetype\Codegen\Generator\Planner\CurrentKeyMode;
use Archetype\Codegen\Generator\Planner\LookupOldKeyPlan;

/**
 * @internal
 * @phpstan-type ResolvedKey array{0:string[], 1:array<string, string>}
 */
final class L2CacheSyncRenderer
{
    /**
     * @param string[] $immediate Local changes applied as soon as the write succeeds.
     * @param string[] $action
     * @param string[] $captureVars
     * @return string[]
     */
    public function renderSyncAction(
        array $immediate,
        array $action,
        array $captureVars,
        ?string $writeClient
    ): array {
        if ($writeClient === null || $writeClient === '') {
            return array_merge($immediate, $action);
        }

        $clientExpr = var_export($writeClient, true);
        $closureSignature = 'function ()';
        if ($captureVars !== []) {
            $closureSignature .= ' use (' . implode(', ', $captureVars) . ')';
        }
        $closureSignature .= ': void {';

        $lines = ["\$__cacheTx = \$this->dataAccess->transactionExecutor({$clientExpr});", ...$immediate];
        $lines[] = 'if ($__cacheTx instanceof \Archetype\Database\TransactionHookExecutor && $__cacheTx->getLevel() > 0) {';
        $lines[] = "    \$__cacheTx->addAfterCommitCallback({$closureSignature}";
        foreach ($action as $line) {
            $lines[] = '        ' . $line;
        }
        $lines[] = '    }, synchronize: true);';
        $lines[] = '} else {';
        foreach ($action as $line) {
            $lines[] = '    ' . $line;
        }
        $lines[] = '}';

        return $lines;
    }

    /**
     * @param string[] $paramOrder
     * @param ResolvedKey|null $current
     * @param ResolvedKey|null $old
     * @param ResolvedKey|null $where
     * @param ResolvedKey|null $lookup
     * @return array{string[], string[], string[], ?string} Preparation, eviction, captures and snapshot change condition.
     */
    public function renderCrudEviction(
        CrudEmissionPlan $plan,
        string $relationId,
        array $paramOrder,
        int $counter,
        ?array $current,
        ?array $old,
        ?string $snapshotVar,
        ?array $where,
        ?array $lookup,
    ): array {
        [$previous, $recovery, $guard] = match ($plan->path) {
            CrudEmissionPath::INSERT_CURRENT,
            CrudEmissionPath::DELETE_CURRENT_ONLY => [null, null, []],

            CrudEmissionPath::UPDATE_WHERE_DUAL,
            CrudEmissionPath::DELETE_WHERE_DUAL,
            CrudEmissionPath::DELETE_WHERE_ONLY => [null, $where, []],

            CrudEmissionPath::UPDATE_LOOKUP_DUAL,
            CrudEmissionPath::DELETE_LOOKUP_DUAL,
            CrudEmissionPath::DELETE_LOOKUP_ONLY => [null, $lookup, []],

            CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE,
            CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE => [$old, $where, []],

            CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP,
            CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP => [$old, $lookup, []],

            CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_CURRENT => [$old, null, []],
            CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED => [$old, null, $this->guardFields($plan)],
            CrudEmissionPath::UPDATE_GUARDED_CURRENT => [null, null, $this->guardFields($plan)],
        };

        [$setup, $action, $captures] = $this->renderKeyEviction(
            $relationId, $paramOrder, $counter, $current, $previous, $recovery,
            $guard, '$fields', $previous === null ? null : $snapshotVar,
        );

        $changed = null;
        if ($previous !== null && $current !== null && $plan->currentKeyMode !== CurrentKeyMode::STABLE) {
            [$currentKey, $oldKey] = $captures;
            $changed = "{$snapshotVar} !== null && {$oldKey} !== {$currentKey}";
            if ($plan->currentKeyMode === CurrentKeyMode::GUARDED) {
                $changed .= ' && (' . $this->maskIncludesKey($this->guardFields($plan), '$fields') . ')';
            }
        }

        return [$setup, $action, $captures, $changed];
    }

    /** @return string[] */
    private function guardFields(CrudEmissionPlan $plan): array
    {
        return match ($plan->currentKeyMode) {
            CurrentKeyMode::STABLE => [],
            CurrentKeyMode::GUARDED => $plan->guardFields ?? throw new \LogicException('Missing collection key guard fields.'),
            CurrentKeyMode::UNAVAILABLE => throw new \LogicException('A guarded write requires a recoverable collection key.'),
        };
    }

    /** @param string[] $fields */
    private function maskIncludesKey(array $fields, string $fieldsVar): string
    {
        return implode(' || ', array_map(
            static fn(string $name): string => 'array_key_exists(' . var_export($name, true) . ', ' . $fieldsVar . ')',
            $fields,
        ));
    }

    /**
     * @param string[] $paramOrder
     * @param ResolvedKey|null $current
     * @param ResolvedKey|null $previous
     * @param ResolvedKey|null $recovery
     * @param string[] $guardFields
     * @return array{string[], string[], string[]} Preparation before SQL, eviction and captured values.
     */
    public function renderKeyEviction(
        string $relationId,
        array $paramOrder,
        int $counter,
        ?array $current,
        ?array $previous = null,
        ?array $recovery = null,
        array $guardFields = [],
        ?string $fieldsVar = null,
        ?string $snapshotVar = null,
    ): array {
        $setup = array_merge($current[0] ?? [], $previous[0] ?? []);
        $old = $previous[1] ?? null;
        if ($recovery !== null) {
            if ($old === null) {
                array_push($setup, ...$recovery[0]);
                $old = $recovery[1];
            } else {
                // Recover the entire tuple from one source. A snapshot may omit the foreign key.
                $missing = implode(' || ', array_map(static fn(string $arg): string => "{$arg} === null", $old));
                $setup[] = "if ({$missing}) {";
                foreach ($recovery[0] as $line) {
                    $setup[] = '    ' . $line;
                }
                foreach ($paramOrder as $name) {
                    $setup[] = "    {$old[$name]} = {$recovery[1][$name]};";
                }
                $setup[] = '}';
            }
        }

        if ($guardFields !== []) {
            if ($fieldsVar === null) {
                throw new \LogicException("Missing field mask for {$relationId}.");
            }
            $guard = $this->maskIncludesKey($guardFields, $fieldsVar);
            $absent = $snapshotVar === null ? '' : "!is_array({$snapshotVar}) && ";
            $message = "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.";
            $setup[] = "if ({$absent}({$guard})) {";
            $setup[] = '    throw new \RuntimeException(' . var_export($message, true) . ');';
            $setup[] = '}';
        }

        // Resolve the same normalized keys for the local snapshot and the deferred callback.
        $literal = var_export($relationId, true);
        $primary = $current[1] ?? $old ?? throw new \LogicException("Missing eviction key for {$relationId}.");
        $key = '$__colCacheKey' . $counter;
        $setup[] = "{$key} = " . $this->keyExpression($literal, $paramOrder, $primary) . ';';
        $captures = [$key];
        $action = [
            "if ({$key} !== null) {",
            "    \$this->l2CollectionCacheEvict({$literal}, {$key});",
            '}',
        ];

        if ($current !== null && $old !== null) {
            $oldKey = '$__colCacheOldKey' . $counter;
            $different = [];
            foreach ($paramOrder as $name) {
                $different[] = "{$old[$name]} !== {$primary[$name]}";
            }
            $setup[] = "{$oldKey} = {$key};";
            $setup[] = 'if (' . implode(' || ', $different) . ') {';
            $setup[] = "    {$oldKey} = " . $this->keyExpression($literal, $paramOrder, $old) . ';';
            $setup[] = '}';
            $captures[] = $oldKey;
            $action[] = "if ({$oldKey} !== null && {$oldKey} !== {$key}) {";
            $action[] = "    \$this->l2CollectionCacheEvict({$literal}, {$oldKey});";
            $action[] = '}';
        }
        return [$setup, $action, $captures];
    }

    /**
     * @param list<string> $expressions ID expressions in lookup statement order.
     * @return ResolvedKey
     */
    public function renderLookupKey(LookupOldKeyPlan $plan, array $expressions, string $prefix, int $counter): array
    {
        $setup = $args = [];
        foreach ($expressions as $idx => $expression) {
            $arg = '$__targetLookupArg' . $counter . '_' . $idx;
            $setup[] = "{$arg} = {$expression};";
            $args[] = $arg;
        }

        $rows = '$__targetLookupRows' . $counter;
        $row = '$__targetLookupRow' . $counter;
        $setup[] = "{$row} = null;";
        $setup[] = 'if (' . $this->completeKey($args) . ') {';
        $setup[] = "    {$rows} = \$this->dataAccess->{$plan->statementId}(" . implode(', ', $args) . ');';
        $setup[] = "    {$row} = is_array({$rows}) ? ({$rows}[0] ?? null) : null;";
        $setup[] = '}';

        $key = [];
        foreach ($plan->rowCandidates as $name => $candidates) {
            $value = 'null';
            foreach (array_reverse($candidates) as $candidate) {
                $column = var_export($candidate, true);
                $value = "is_array({$row}) && array_key_exists({$column}, {$row}) ? {$row}[{$column}] : ({$value})";
            }

            $arg = $prefix . $counter . '_' . count($key);
            $setup[] = "{$arg} = {$value};";
            $key[$name] = $arg;
        }
        return [$setup, $key];
    }

    public function renderSnapshotReadExpr(string $property, string $column, string $snapshotVar): string
    {
        $candidates = $property !== $column && !str_contains($property, '.') ? [$property, $column] : [$column];
        $expr = 'null';
        foreach (array_reverse($candidates) as $candidate) {
            $key = var_export($candidate, true);
            $expr = "(is_array({$snapshotVar}) && array_key_exists({$key}, {$snapshotVar}) ? {$snapshotVar}[{$key}] : {$expr})";
        }
        return $expr;
    }

    /** @param string[] $values */
    private function completeKey(array $values): string
    {
        return implode(' && ', array_map(static fn(string $arg): string => "{$arg} !== null", $values));
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $args
     */
    private function keyExpression(string $relation, array $paramOrder, array $args): string
    {
        $params = [];
        foreach ($paramOrder as $name) {
            $params[] = var_export($name, true) . ' => ' . $args[$name];
        }

        return $this->completeKey($args) . ' ? $this->l2CollectionCacheKey(' . $relation . ', ['
            . implode(', ', $params) . ']) : null';
    }
}
