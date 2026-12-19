<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\Planner\CrudEmissionPath;
use Archetype\Codegen\Generator\Planner\CrudEmissionPlan;
use Archetype\Codegen\Generator\Planner\CurrentKeyMode;

/**
 * @internal
 * @phpstan-type ResolvedKey array{0:string[], 1:array<string, string>, 2:string[]}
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

        $lines = $setup;
        $lines[] = "\$__cacheTx = \$this->dataAccess->transactionExecutor({$clientExpr});";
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
     * Each resolved key carries its setup lines, argument variables and closure captures.
     *
     * @param string[] $paramOrder
     * @param ResolvedKey|null $current
     * @param ResolvedKey|null $old
     * @param ResolvedKey|null $where
     * @param ResolvedKey|null $lookup
     * @return array{string[], string[], string[]}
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
        [$recovery, $snapshot, $guard] = match ($plan->path) {
            CrudEmissionPath::INSERT_CURRENT,
            CrudEmissionPath::DELETE_CURRENT_ONLY => [null, null, []],

            CrudEmissionPath::UPDATE_WHERE_DUAL,
            CrudEmissionPath::DELETE_WHERE_DUAL,
            CrudEmissionPath::DELETE_WHERE_ONLY => [$where, null, []],

            CrudEmissionPath::UPDATE_LOOKUP_DUAL,
            CrudEmissionPath::DELETE_LOOKUP_DUAL,
            CrudEmissionPath::DELETE_LOOKUP_ONLY => [$lookup, null, []],

            CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE,
            CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE => [$where, $snapshotVar, []],

            CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP,
            CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP => [$lookup, $snapshotVar, []],

            CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_CURRENT => [null, $snapshotVar, []],
            CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED => [null, $snapshotVar, $this->guardFields($plan)],
            CrudEmissionPath::UPDATE_GUARDED_CURRENT => [null, null, $this->guardFields($plan)],
        };

        // Capture arguments before the write. The eviction itself can run after commit.
        $previous = $plan->path === CrudEmissionPath::INSERT_CURRENT ? null : $old;
        $setup = array_merge($current[0] ?? [], $previous[0] ?? [], $recovery[0] ?? []);
        $captures = array_merge($current[2] ?? [], $previous[2] ?? [], $recovery[2] ?? []);

        [$guardSetup, $action] = $this->renderKeyEviction(
            $relationId, $paramOrder, $counter, $current[1] ?? null, $previous[1] ?? null,
            $snapshot, $recovery[1] ?? null, $guard, '$fields',
        );
        return [array_merge($setup, $guardSetup), $action, $captures];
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

    /**
     * @param string[] $paramOrder
     * @param array<string, string>|null $current
     * @param array<string, string>|null $previous
     * @param array<string, string>|null $recovered
     * @param string[] $guardFields
     * @return array{string[], string[]} Validation before SQL and eviction after a successful write.
     */
    public function renderKeyEviction(
        string $relationId,
        array $paramOrder,
        int $counter,
        ?array $current,
        ?array $previous,
        ?string $snapshot,
        ?array $recovered,
        array $guardFields,
        ?string $fieldsVar,
    ): array {
        $literal = var_export($relationId, true);
        $indent = $snapshot === null ? 0 : 4;
        $setup = [];
        if ($guardFields !== []) {
            if ($fieldsVar === null) {
                throw new \LogicException("Missing field mask for {$relationId}.");
            }
            $guard = implode(' && ', array_map(
                static fn(string $name): string => '!array_key_exists(' . var_export($name, true) . ', ' . $fieldsVar . ')',
                $guardFields,
            ));
            $setup = $this->renderDynamicFieldsMutationGuardSetup($guard, $relationId, $snapshot);
            $action = $this->renderGuardedCurrentKeyAction($guard, $relationId, $paramOrder, $current, $counter, $indent);
        } elseif ($current !== null && $recovered !== null) {
            $action = $this->renderCollectionCacheDualKeyEvictAction(
                $literal, $paramOrder, $current, $recovered, $counter, $indent,
            );
        } else {
            $args = $current ?? $recovered ?? throw new \LogicException("Missing eviction key for {$relationId}.");
            $action = $this->renderCollectionCacheKeyEvictAction($literal, $paramOrder, $args, $counter, $indent);
        }

        if ($snapshot !== null) {
            $action = [
                "if (!is_array({$snapshot})) {",
                ...$action,
                '} else {',
                ...$this->renderCollectionCacheDualKeyEvictAction($literal, $paramOrder, $current, $previous, $counter, 4),
                '}',
            ];
        }

        return [$setup, $action];
    }

    /** @return string[] */
    private function renderDynamicFieldsMutationGuardSetup(
        ?string $stableExpr,
        string $relationId,
        ?string $snapshotVar = null,
    ): array {
        if ($stableExpr === null || $stableExpr === 'true') {
            return [];
        }

        $missing = $snapshotVar !== null ? "!is_array({$snapshotVar}) && " : '';
        return [
            "if ({$missing}!({$stableExpr})) {",
            '    ' . $this->guardFailure($relationId),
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
        string $relationId,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0,
    ): array {
        $literal = var_export($relationId, true);
        if ($stableExpr === 'true') {
            return $this->renderCollectionCacheKeyEvictAction($literal, $paramOrder, $argVars, $counter, $indent);
        }

        $pad = str_repeat(' ', $indent);
        return [
            "{$pad}if ({$stableExpr}) {",
            ...$this->renderCollectionCacheKeyEvictAction($literal, $paramOrder, $argVars, $counter, $indent + 4),
            "{$pad}} else {",
            $pad . '    ' . $this->guardFailure($relationId),
            "{$pad}}",
        ];
    }

    private function guardFailure(string $relationId): string
    {
        $message = "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.";
        return 'throw new \RuntimeException(' . var_export($message, true) . ');';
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
        int $indent = 0
    ): array {
        $pad = str_repeat(' ', $indent);
        $hasNullVar = '$__colCacheHasNull' . $counter;
        $paramsVar = '$__colCacheParams' . $counter;
        $keyVar = '$__colCacheKey' . $counter;
        $lines = [];
        $lines[] = "{$pad}{$hasNullVar} = false;";
        $lines[] = "{$pad}{$paramsVar} = [];";
        foreach ($paramOrder as $paramName) {
            $argVar = $argVars[$paramName];
            $paramNameLiteral = var_export($paramName, true);
            $lines[] = "{$pad}if ({$argVar} === null) {";
            $lines[] = "{$pad}    {$hasNullVar} = true;";
            $lines[] = "{$pad}}";
            $lines[] = "{$pad}{$paramsVar}[{$paramNameLiteral}] = {$argVar};";
        }
        $lines[] = "{$pad}if (!{$hasNullVar}) {";
        $lines[] = "{$pad}    {$keyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$paramsVar});";
        $lines[] = "{$pad}    \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$keyVar});";
        $lines[] = "{$pad}}";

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
        int $indent = 0
    ): array {
        $pad = str_repeat(' ', $indent);
        $newHasNullVar = '$__colCacheHasNull' . $counter;
        $newParamsVar = '$__colCacheParams' . $counter;
        $newKeyVar = '$__colCacheKey' . $counter;
        $oldHasNullVar = '$__colCacheOldHasNull' . $counter;
        $oldParamsVar = '$__colCacheOldParams' . $counter;
        $oldKeyVar = '$__colCacheOldKey' . $counter;
        $lines = [];

        $lines[] = "{$pad}{$newKeyVar} = null;";
        $lines[] = "{$pad}{$oldKeyVar} = null;";
        $lines[] = "{$pad}{$newHasNullVar} = false;";
        $lines[] = "{$pad}{$newParamsVar} = [];";
        $lines[] = "{$pad}{$oldHasNullVar} = false;";
        $lines[] = "{$pad}{$oldParamsVar} = [];";

        foreach ($paramOrder as $paramName) {
            $newArgVar = $newArgVars[$paramName];
            $oldArgVar = $oldArgVars[$paramName];
            $paramNameLiteral = var_export($paramName, true);

            $lines[] = "{$pad}if ({$newArgVar} === null) {";
            $lines[] = "{$pad}    {$newHasNullVar} = true;";
            $lines[] = "{$pad}}";
            $lines[] = "{$pad}{$newParamsVar}[{$paramNameLiteral}] = {$newArgVar};";

            $lines[] = "{$pad}if ({$oldArgVar} === null) {";
            $lines[] = "{$pad}    {$oldHasNullVar} = true;";
            $lines[] = "{$pad}}";
            $lines[] = "{$pad}{$oldParamsVar}[{$paramNameLiteral}] = {$oldArgVar};";
        }

        $lines[] = "{$pad}if (!{$newHasNullVar}) {";
        $lines[] = "{$pad}    {$newKeyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$newParamsVar});";
        $lines[] = "{$pad}    \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$newKeyVar});";
        $lines[] = "{$pad}}";
        $lines[] = "{$pad}if (!{$oldHasNullVar}) {";
        $lines[] = "{$pad}    {$oldKeyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$oldParamsVar});";
        $lines[] = "{$pad}    if ({$oldKeyVar} !== {$newKeyVar}) {";
        $lines[] = "{$pad}        \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$oldKeyVar});";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}}";

        return $lines;
    }
}
