<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Planning\CrudEvictionPlan;
use Archetype\Codegen\Planning\CrudSide;
use Archetype\Codegen\Planning\LookupOldKeyPlan;
use Archetype\Codegen\Planning\RelationEvictionPlan;

/**
 * @internal
 * @phpstan-type ResolvedKey array{0:string[], 1:array<string, string>}
 * @phpstan-type SnapshotKey array{0:string[], 1:array<string, string>, known:string}
 */
final class L2CacheSyncRenderer
{
    /** @param array<string, array<string, true>> $evictCollectionRegions */
    public function __construct(private readonly array $evictCollectionRegions = []) {}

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
        string $hooks,
    ): array {
        $lines = [...$immediate, "if ({$hooks} !== null) {"];
        foreach ($this->afterCommit($action, $captureVars, $hooks) as $line) {
            $lines[] = '    ' . $line;
        }
        $lines[] = '} else {';
        foreach ($action as $line) {
            $lines[] = '    ' . $line;
        }
        $lines[] = '}';
        return $lines;
    }

    /**
     * @param string[] $action
     * @param string[] $captureVars
     * @return string[]
     */
    public function afterCommit(array $action, array $captureVars, string $hooks, ?string $changed = null): array
    {
        $lines = [];
        if ($changed !== null) {
            // Before a bulk call the final key sets are not known yet.
            $captureVars = array_map(static fn(string $var): string => '&' . $var, [$changed, ...$captureVars]);
            $lines[] = "{$changed} = true;";
        }
        $captures = $captureVars === [] ? '' : ' use (' . implode(', ', $captureVars) . ')';
        $operator = $changed === null ? '->' : '?->';
        $lines[] = "{$hooks}{$operator}addAfterCommitCallback(function (){$captures}: void {";
        if ($changed !== null) {
            $lines[] = "    if (!{$changed}) {";
            $lines[] = '        return;';
            $lines[] = '    }';
        }
        foreach ($action as $line) {
            $lines[] = '    ' . $line;
        }
        $lines[] = '}, synchronize: true);';
        return $lines;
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
     * @param ResolvedKey|null $current
     * @param string[] $reads
     * @param SnapshotKey|null $previous
     * @param ResolvedKey|null $recovery
     * @return array{string[], string[], string[]} Preparation before SQL, eviction and captured values.
     */
    public function renderKeyEviction(
        MethodScope $scope,
        CrudEvictionPlan|RelationEvictionPlan $plan,
        int $counter,
        ?array $current,
        array &$reads,
        ?array $previous = null,
        ?array $recovery = null,
        ?string $fieldsVar = null,
    ): array {
        $relationId = $plan->relationId;
        $paramOrder = $plan->order;
        array_push($reads, ...($previous[0] ?? []));
        $old = $previous[1] ?? null;
        if ($recovery !== null) {
            if ($old === null) {
                array_push($reads, ...$recovery[0]);
                $old = $recovery[1];
            } else {
                // Recover the entire tuple from one source. A snapshot may omit the foreign key.
                $reads[] = "if (!({$previous['known']})) {";
                foreach ($recovery[0] as $line) {
                    $reads[] = '    ' . $line;
                }
                foreach ($paramOrder as $name) {
                    $reads[] = "    {$old[$name]} = {$recovery[1][$name]};";
                }
                $reads[] = '}';
            }
        }

        // Any lookup can invoke a SQL observer that edits the entity before binding.
        $setup = $current[0] ?? [];
        $known = null;
        if ($plan instanceof CrudEvictionPlan && $plan->maskFields !== []) {
            if ($fieldsVar === null) {
                throw new \LogicException("Missing field mask for {$relationId}.");
            }
            if ($plan->guardFields !== []) {
                if ($previous !== null) {
                    $known = $scope->fresh('__colCacheKnown' . $counter);
                    $setup[] = "{$known} = {$previous['known']};";
                }
                $guard = $this->maskIncludesKey($plan->guardFields, $fieldsVar);
                $absent = $known === null ? '' : "!{$known} && ";
                $keys = implode(', ', $plan->guardFields);
                $columns = implode(', ', $plan->columns);
                $message = "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key. Fields [{$keys}]. Required columns [{$columns}].";
                $setup[] = "if ({$absent}({$guard})) {";
                $setup[] = '    throw new \RuntimeException(' . var_export($message, true) . ');';
                $setup[] = '}';
            }
            // An unselected field can have an unsaved value on the PHP object.
            if ($old !== null && $current !== null) {
                $available = $known === null ? '' : "{$known} && ";
                foreach ($plan->maskFields as $name => $fields) {
                    $selected = $this->maskIncludesKey($fields, $fieldsVar);
                    $setup[] = "if ({$available}!({$selected})) {";
                    $setup[] = "    {$current[1][$name]} = {$old[$name]};";
                    $setup[] = '}';
                }
            }
        }

        if ($plan instanceof CrudEvictionPlan && $old !== null && $current !== null) {
            foreach ($plan->unchanged as $name) {
                if ($known === null) {
                    $current[1][$name] = $old[$name];
                } else {
                    $setup[] = "if ({$known}) {";
                    $setup[] = "    {$current[1][$name]} = {$old[$name]};";
                    $setup[] = '}';
                }
            }
        }

        // Resolve the same normalized keys for the local snapshot and the deferred callback.
        $literal = var_export($relationId, true);
        $primary = $current[1] ?? $old ?? throw new \LogicException("Missing eviction key for {$relationId}.");
        $side = $plan instanceof CrudEvictionPlan ? $plan->side : CrudSide::TARGET;
        [$key, $compute, $action] = $this->currentKeyEviction($scope, $relationId, $paramOrder, $primary, $counter, $side);
        $setup[] = $compute;
        $captures = [$key];

        if ($current !== null && $old !== null) {
            $oldKey = $scope->fresh('__colCacheOldKey' . $counter);
            $setup[] = "{$oldKey} = " . $this->keyExpression($relationId, $paramOrder, $old, $side) . ';';
            // A region covers both sides of the move. Retain the two values for snapshot checks.
            $region = '\Archetype\Cache\CollectionCacheKey::EVICT_REGION';
            $captures[] = $oldKey;
            $action = [
                "if ({$key} === {$region} || {$oldKey} === {$region}) {",
                "    \$this->l2CollectionCacheEvict({$literal}, {$region});",
                '} else {',
                "    if ({$key} !== null) {",
                "        \$this->l2CollectionCacheEvict({$literal}, {$key});",
                '    }',
                "    if ({$oldKey} !== null && {$oldKey} !== {$key}) {",
                "        \$this->l2CollectionCacheEvict({$literal}, {$oldKey});",
                '    }',
                '}',
            ];
        }
        return [$setup, $action, $captures];
    }

    /**
     * @param string[] $order
     * @param array<string, string> $args
     * @return array{string, string, list<string>} Captured key, assignment and action.
     */
    public function currentKeyEviction(
        MethodScope $scope,
        string $relationId,
        array $order,
        array $args,
        int $counter,
        CrudSide $side = CrudSide::TARGET,
    ): array {
        $literal = var_export($relationId, true);
        $key = $scope->fresh('__colCacheKey' . $counter);
        $compute = "{$key} = " . $this->keyExpression($relationId, $order, $args, $side) . ';';
        return [$key, $compute, [
            "if ({$key} !== null) {",
            "    \$this->l2CollectionCacheEvict({$literal}, {$key});",
            '}',
        ]];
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
        $method = $plan->source->statementId;
        $error = static fn(string $reason): string => 'throw new \UnexpectedValueException('
            . var_export("Lookup '{$method}' cannot recover the previous collection key, {$reason}.", true) . ');';
        foreach ($args as $idx => $arg) {
            $type = $plan->source->arguments[$idx]['type'];
            array_push($setup, ...LookupRowRenderer::argument(
                $type, $arg, $error("missing ID or invalid {$type} value"),
            ));
        }
        $setup[] = "{$rows} = \$this->dataAccess->{$method}(" . implode(', ', $args) . ');';
        $setup[] = "if (!is_array({$rows}) || {$rows} === []) {";
        $setup[] = '    ' . $error('no row');
        $setup[] = '}';
        $setup[] = "if (count({$rows}) !== 1) {";
        $setup[] = '    ' . $error('multiple rows');
        $setup[] = '}';
        $setup[] = "{$row} = {$rows}[0] ?? null;";
        $matches = LookupRowRenderer::matchesId($plan->source, $row, $args);
        $setup[] = "if (!is_array({$row}) || !({$matches})) {";
        $setup[] = '    ' . $error('missing or mismatched ID');
        $setup[] = '}';

        $key = [];
        foreach ($plan->rowColumns as $name => $output) {
            $column = var_export($output, true);
            $arg = $scope->fresh($prefix . $counter . '_' . count($key));
            $setup[] = "{$arg} = {$row}[{$column}] ?? null;";
            $setup[] = "if (!is_scalar({$arg}) && ({$arg} !== null || !array_key_exists({$column}, {$row}))) {";
            $setup[] = '    ' . $error("missing or invalid column '{$output}'");
            $setup[] = '}';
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
    public function keyExpression(
        string $relation,
        array $paramOrder,
        array $args,
        CrudSide $side = CrudSide::TARGET,
    ): string {
        // SQL NULL means no owner. A non-null value that cannot identify the
        // loader's key must invalidate the region under the same commit rules.
        $region = '\Archetype\Cache\CollectionCacheKey::EVICT_REGION';
        if (isset($this->evictCollectionRegions[$side->value][$relation])) {
            // A custom predicate may also select rows containing SQL NULL.
            return $region;
        }
        $params = [];
        foreach ($paramOrder as $name) {
            $params[] = var_export($name, true) . ' => ' . $args[$name];
        }
        $expression = '($this->l2CollectionCacheKey(' . var_export($relation, true) . ', ['
            . implode(', ', $params) . ']) ?? ' . $region . ')';

        return $this->completeKey($args) . ' ? ' . $expression . ' : null';
    }
}
