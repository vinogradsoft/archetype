<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Planning\CrudEmissionPlan;
use Archetype\Codegen\Planning\LookupOldKeyPlan;

/**
 * @internal
 * @phpstan-type ResolvedKey array{0:string[], 1:array<string, string>}
 * @phpstan-type SnapshotKey array{0:string[], 1:array<string, string>, known:string}
 */
final class L2CacheSyncRenderer
{
    /**
     * The same action also runs inline. Its locals and captures have already been
     * allocated together in the enclosing method. The callback adds no variables.
     *
     * @param string[] $immediate Local changes applied as soon as the write succeeds.
     * @param string[] $action
     * @param string[] $captureVars
     * @return string[]
     */
    public function renderSyncAction(
        array $immediate,
        array $action,
        array $captureVars,
        ?string $writeClient,
        string $transaction,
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

        $lines = ["{$transaction} = \$this->dataAccess->transactionExecutor({$clientExpr});", ...$immediate];
        $lines[] = "if ({$transaction} instanceof \\Archetype\\Database\\TransactionHookExecutor && {$transaction}->getLevel() > 0) {";
        $lines[] = "    {$transaction}->addAfterCommitCallback({$closureSignature}";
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
        MethodScope $scope,
        CrudEmissionPlan $plan,
        string $relationId,
        array $paramOrder,
        int $counter,
        ?array $current,
        ?array $old,
        ?array $where,
        ?array $lookup,
    ): array {
        $previous = $plan->path->usesSnapshot() ? $old : null;
        $recovery = match (true) {
            $plan->path->usesWhere() => $where,
            $plan->path->usesLookup() => $lookup,
            default => null,
        };

        [$setup, $action, $captures] = $this->renderKeyEviction(
            $scope, $relationId, $paramOrder, $counter, $current, $previous, $recovery,
            $plan->maskFields, '$fields',
        );

        $changed = null;
        if ($plan->removesChangedSnapshot()) {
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
        MethodScope $scope,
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
                    $known = $scope->fresh('__colCacheKnown' . $counter);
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
        $key = $scope->fresh('__colCacheKey' . $counter);
        $setup[] = "{$key} = " . $this->keyExpression($literal, $paramOrder, $primary) . ';';
        $captures = [$key];
        $action = [
            "if ({$key} !== null) {",
            "    \$this->l2CollectionCacheEvict({$literal}, {$key});",
            '}',
        ];

        if ($current !== null && $old !== null) {
            $oldKey = $scope->fresh('__colCacheOldKey' . $counter);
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
    public function renderLookupKey(MethodScope $scope, LookupOldKeyPlan $plan, array $expressions, string $prefix, int $counter): array
    {
        $setup = $args = [];
        foreach ($expressions as $idx => $expression) {
            $arg = $scope->fresh('__targetLookupArg' . $counter . '_' . $idx);
            $setup[] = "{$arg} = {$expression};";
            $args[] = $arg;
        }

        $rows = $scope->fresh('__targetLookupRows' . $counter);
        $row = $scope->fresh('__targetLookupRow' . $counter);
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

            $arg = $scope->fresh($prefix . $counter . '_' . count($key));
            $setup[] = "{$arg} = {$value};";
            $key[$name] = $arg;
        }
        return [$setup, $key];
    }

    /**
     * @param array<string, list<string>> $components
     * @return SnapshotKey
     */
    public function renderSnapshotKey(MethodScope $scope, array $components, string $snapshot, string $prefix, int $counter): array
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
            $arg = $scope->fresh($prefix . $counter . '_' . count($args));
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
