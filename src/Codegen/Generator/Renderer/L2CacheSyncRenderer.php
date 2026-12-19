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
     * @param string[] $setup
     * @param string[] $action
     * @param string[] $captureVars
     * @return string[]
     */
    public function renderSyncAction(
        array $setup,
        array $action,
        array $captureVars,
        ?string $writeClient
    ): array {
        if ($writeClient === null || $writeClient === '') {
            return array_merge($setup, $action);
        }

        $clientExpr = var_export($writeClient, true);
        $closureSignature = 'function ()';
        if ($captureVars !== []) {
            $closureSignature .= ' use (' . implode(', ', $captureVars) . ')';
        }
        $closureSignature .= ': void {';

        $lines = ["\$__cacheTx = \$this->dataAccess->transactionExecutor({$clientExpr});", ...$setup];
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
            $different = [];
            foreach ($paramOrder as $name) {
                $different[] = "{$previous[1][$name]} !== {$current[1][$name]}";
            }
            $changed = "{$snapshotVar} !== null && (" . implode(' || ', $different) . ')';
            if ($plan->currentKeyMode === CurrentKeyMode::GUARDED) {
                $changed .= ' && !(' . $this->untouchedFields($this->guardFields($plan), '$fields') . ')';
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
    private function untouchedFields(array $fields, string $fieldsVar): string
    {
        return implode(' && ', array_map(
            static fn(string $name): string => '!array_key_exists(' . var_export($name, true) . ', ' . $fieldsVar . ')',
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
        ?array $previous,
        ?array $recovery,
        array $guardFields,
        ?string $fieldsVar,
        ?string $snapshotVar,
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
            $guard = $this->untouchedFields($guardFields, $fieldsVar);
            $absent = $snapshotVar === null ? '' : "!is_array({$snapshotVar}) && ";
            $message = "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.";
            $setup[] = "if ({$absent}!({$guard})) {";
            $setup[] = '    throw new \RuntimeException(' . var_export($message, true) . ');';
            $setup[] = '}';
        }

        // The callback needs only the final key values, even for a deferred commit.
        $literal = var_export($relationId, true);
        $args = $current[1] ?? null;
        if ($args !== null && $old !== null) {
            $action = $this->renderCollectionCacheDualKeyEvictAction($literal, $paramOrder, $args, $old, $counter);
            return [$setup, $action, [...array_values($args), ...array_values($old)]];
        }

        $args ??= $old ?? throw new \LogicException("Missing eviction key for {$relationId}.");
        $action = $this->renderCollectionCacheKeyEvictAction($literal, $paramOrder, $args, $counter);
        return [$setup, $action, array_values($args)];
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

        $hasNull = '$__targetLookupHasNull' . $counter;
        $rows = '$__targetLookupRows' . $counter;
        $row = '$__targetLookupRow' . $counter;
        $setup[] = "{$hasNull} = false;";
        foreach ($args as $arg) {
            $setup[] = "if ({$arg} === null) {";
            $setup[] = "    {$hasNull} = true;";
            $setup[] = '}';
        }
        $setup[] = "{$row} = null;";
        $setup[] = "if (!{$hasNull}) {";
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

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    public function renderCollectionCacheKeyEvictAction(
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
    ): array {
        $hasNullVar = '$__colCacheHasNull' . $counter;
        $paramsVar = '$__colCacheParams' . $counter;
        $keyVar = '$__colCacheKey' . $counter;
        $lines = [];
        $lines[] = "{$hasNullVar} = false;";
        $lines[] = "{$paramsVar} = [];";
        foreach ($paramOrder as $paramName) {
            $argVar = $argVars[$paramName];
            $paramNameLiteral = var_export($paramName, true);
            $lines[] = "if ({$argVar} === null) {";
            $lines[] = "    {$hasNullVar} = true;";
            $lines[] = "}";
            $lines[] = "{$paramsVar}[{$paramNameLiteral}] = {$argVar};";
        }
        $lines[] = "if (!{$hasNullVar}) {";
        $lines[] = "    {$keyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$paramsVar});";
        $lines[] = "    \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$keyVar});";
        $lines[] = "}";

        return $lines;
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $newArgVars
     * @param array<string, string> $oldArgVars
     * @return string[]
     */
    private function renderCollectionCacheDualKeyEvictAction(
        string $relationIdLiteral,
        array $paramOrder,
        array $newArgVars,
        array $oldArgVars,
        int $counter,
    ): array {
        $newHasNullVar = '$__colCacheHasNull' . $counter;
        $newParamsVar = '$__colCacheParams' . $counter;
        $newKeyVar = '$__colCacheKey' . $counter;
        $oldHasNullVar = '$__colCacheOldHasNull' . $counter;
        $oldParamsVar = '$__colCacheOldParams' . $counter;
        $oldKeyVar = '$__colCacheOldKey' . $counter;
        $lines = [];

        $lines[] = "{$newKeyVar} = null;";
        $lines[] = "{$oldKeyVar} = null;";
        $lines[] = "{$newHasNullVar} = false;";
        $lines[] = "{$newParamsVar} = [];";
        $lines[] = "{$oldHasNullVar} = false;";
        $lines[] = "{$oldParamsVar} = [];";

        foreach ($paramOrder as $paramName) {
            $newArgVar = $newArgVars[$paramName];
            $oldArgVar = $oldArgVars[$paramName];
            $paramNameLiteral = var_export($paramName, true);

            $lines[] = "if ({$newArgVar} === null) {";
            $lines[] = "    {$newHasNullVar} = true;";
            $lines[] = "}";
            $lines[] = "{$newParamsVar}[{$paramNameLiteral}] = {$newArgVar};";

            $lines[] = "if ({$oldArgVar} === null) {";
            $lines[] = "    {$oldHasNullVar} = true;";
            $lines[] = "}";
            $lines[] = "{$oldParamsVar}[{$paramNameLiteral}] = {$oldArgVar};";
        }

        $lines[] = "if (!{$newHasNullVar}) {";
        $lines[] = "    {$newKeyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$newParamsVar});";
        $lines[] = "    \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$newKeyVar});";
        $lines[] = "}";
        $lines[] = "if (!{$oldHasNullVar}) {";
        $lines[] = "    {$oldKeyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$oldParamsVar});";
        $lines[] = "    if ({$oldKeyVar} !== {$newKeyVar}) {";
        $lines[] = "        \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$oldKeyVar});";
        $lines[] = "    }";
        $lines[] = "}";

        return $lines;
    }
}
