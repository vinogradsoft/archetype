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
 * @phpstan-type SnapshotKey array{0:string[], 1:array<string, string>, known:string}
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
     * @param SnapshotKey|null $old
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
        ?array $where,
        ?array $lookup,
    ): array {
        [$previous, $recovery] = match ($plan->path) {
            CrudEmissionPath::INSERT_CURRENT,
            CrudEmissionPath::UPDATE_GUARDED_CURRENT,
            CrudEmissionPath::DELETE_CURRENT_ONLY => [null, null],

            CrudEmissionPath::UPDATE_WHERE_DUAL,
            CrudEmissionPath::DELETE_WHERE_DUAL,
            CrudEmissionPath::DELETE_WHERE_ONLY => [null, $where],

            CrudEmissionPath::UPDATE_LOOKUP_DUAL,
            CrudEmissionPath::DELETE_LOOKUP_DUAL,
            CrudEmissionPath::DELETE_LOOKUP_ONLY => [null, $lookup],

            CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE,
            CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE => [$old, $where],

            CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP,
            CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP => [$old, $lookup],

            CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED,
            CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_CURRENT => [$old, null],
        };

        [$setup, $action, $captures] = $this->renderKeyEviction(
            $relationId, $paramOrder, $counter, $current, $previous, $recovery,
            $plan->maskFields, '$fields',
        );

        $changed = null;
        if ($previous !== null && $current !== null && $plan->currentKeyMode !== CurrentKeyMode::STABLE) {
            [$currentKey, $oldKey] = $captures;
            $changed = "{$oldKey} !== {$currentKey}";
        }

        return [$setup, $action, $captures, $changed];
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
     * @param SnapshotKey|null $previous
     * @param ResolvedKey|null $recovery
     * @param array<string, list<string>> $maskFields
     * @return array{string[], string[], string[]} Preparation before SQL, eviction and captured values.
     */
    public function renderKeyEviction(
        string $relationId,
        array $paramOrder,
        int $counter,
        ?array $current,
        ?array $previous = null,
        ?array $recovery = null,
        array $maskFields = [],
        ?string $fieldsVar = null,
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

        if ($maskFields !== []) {
            if ($fieldsVar === null) {
                throw new \LogicException("Missing field mask for {$relationId}.");
            }
            $known = null;
            if ($recovery === null) {
                if ($previous !== null) {
                    $known = '$__colCacheKnown' . $counter;
                    $setup[] = "{$known} = {$previous['known']};";
                }
                $guard = $this->maskIncludesKey(array_unique(array_merge(...array_values($maskFields))), $fieldsVar);
                $absent = $known === null ? '' : "!{$known} && ";
                $message = "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.";
                $setup[] = "if ({$absent}({$guard})) {";
                $setup[] = '    throw new \RuntimeException(' . var_export($message, true) . ');';
                $setup[] = '}';
            }
            // An unselected field can have an unsaved value on the PHP object.
            if ($old !== null && $current !== null) {
                $available = $known === null ? '' : "{$known} && ";
                foreach ($maskFields as $name => $fields) {
                    $selected = $this->maskIncludesKey($fields, $fieldsVar);
                    $setup[] = "if ({$available}!({$selected})) {";
                    $setup[] = "    {$current[1][$name]} = {$old[$name]};";
                    $setup[] = '}';
                }
            }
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

    /**
     * @param array<string, list<string>> $components
     * @return SnapshotKey
     */
    public function renderSnapshotKey(array $components, string $snapshot, string $prefix, int $counter): array
    {
        $setup = $args = [];
        $known = ["is_array({$snapshot})"];
        foreach ($components as $name => $candidates) {
            $expr = 'null';
            $exists = [];
            foreach (array_reverse($candidates) as $candidate) {
                $field = var_export($candidate, true);
                $check = "array_key_exists({$field}, {$snapshot})";
                $exists[] = $check;
                $expr = "(is_array({$snapshot}) && {$check} ? {$snapshot}[{$field}] : {$expr})";
            }
            $arg = $prefix . $counter . '_' . count($args);
            $setup[] = "{$arg} = {$expr};";
            $args[$name] = $arg;
            $known[] = '(' . implode(' || ', $exists) . ')';
        }

        // A missing field gives no evidence about ownership. An explicit null means no owner.
        return [$setup, $args, 'known' => implode(' && ', $known)];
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
