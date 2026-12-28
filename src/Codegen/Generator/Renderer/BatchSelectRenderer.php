<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\BatchSelectPlan;
use Archetype\Codegen\Planning\RelationPlan;

/** @internal Group batch rows by their SQL owner across chunks and collection cache hits. */
final readonly class BatchSelectRenderer
{
    public function __construct(
        private GeneratorContext $context,
        private IdentityMapRenderer $identityMapRenderer,
        private MethodScope $scope,
    ) {}

    /** @return string[] */
    public function render(RelationPlan $parentPlan, int $indent): array
    {
        $assignments = new RelationAssignmentRenderer($this->scope);
        $groups = $this->scope->local('__groups');
        $batchRows = $this->scope->local('__batchRows');
        $batchTx = $this->scope->local('__batchTx');
        $chunk = $this->scope->local('__chunk');
        $batchRow = $this->scope->local('__row');
        $items = $this->scope->local('__items');
        $batchKey = $this->scope->local('__entityKey');
        $owner = $this->scope->local('__owner');
        $key = $this->scope->local('__key');
        $storeRows = $this->scope->local('__storeRows');
        $parents = $this->scope->local('__parents');
        $parent = $this->scope->local('__parent');
        $value = $this->scope->local('__value');
        $lines = [];
        $pad = str_repeat(' ', $indent);
        foreach ($parentPlan->selects as $path) {
            $relation = $path->load;
            if (!$relation instanceof BatchSelectPlan) {
                continue;
            }
            $statement = $this->context->mapping->select($relation->batchSelectId);
            $method = $statement->id;
            $plan = $statement->relations;
            $keys = $this->scope->local('__relKeys' . $path->id);
            $objects = $this->scope->local('__relObjects' . $path->id);
            $cache = $relation->cacheId;
            $lines[] = "{$pad}if ({$keys} !== []) {";
            $depth = RelationSelectRenderer::depthArguments($this->scope, $parentPlan, $plan, $relation, $pad . '    ', $lines);
            $lines[] = "{$pad}    {$groups} = [];";
            $row = null;
            if ($plan !== null) {
                $lines[] = "{$pad}    {$batchRows} = [];";
            } else {
                $args = $batchRow;
                if ($statement->rowTransaction) {
                    array_push($lines, ...$this->identityMapRenderer->renderReadTransaction($statement, $batchTx, $indent + 4));
                    $args .= ", {$batchTx}";
                }
                $row = '$this->' . GeneratedNames::relationHydrator($method) . "({$args})";
            }
            $literal = var_export($cache, true);
            $collection = $relation->kind === RelationMapIr::KIND_COLLECTION;
            if ($collection) {
                if ($plan !== null) {
                    $lines[] = "{$pad}    {$this->scope->local('__knownOwners')} = [];";
                }
                if ($cache !== null) {
                    array_push($lines, ...$this->renderBatchCacheHits($row, $literal, $keys, $pad . '    '));
                }
                array_push($lines, ...$this->renderKeyedBatchLoop($relation, $keys, $pad . '    '));
                $inside = $pad . '        ';
            } else {
                $chunks = $relation->batchChunk !== null
                    ? "array_chunk({$keys}, {$relation->batchChunk})"
                    : "({$keys} === [] ? [] : [array_values({$keys})])";
                $lines[] = "{$pad}    foreach ({$chunks} as {$chunk}) {";
                $lines[] = "{$pad}        foreach (\$this->dataAccess->{$method}({$chunk}) as {$batchRow}) {";
                $inside = $pad . '            ';
            }
            if ($plan === null) {
                array_push($lines, ...$this->renderBatchGrouping($relation, $row, $inside));
            } else {
                if ($collection) {
                    $lines[] = "{$inside}{$this->scope->local('__knownOwners')}[] = {$owner};";
                }
                $lines[] = "{$inside}{$batchRows}[] = {$batchRow};";
            }
            if (!$collection) {
                $lines[] = "{$pad}        }";
            }
            $lines[] = "{$pad}    }";
            if ($plan !== null) {
                // Nested relations use one index across all chunks and hits to coalesce joined rows.
                $hydrate = GeneratedNames::relationHydrator($method);
                $entityKey = $this->context->renderInlineKeyExpr($batchRow, $plan->root->idColumns, '');
                $lines[] = "{$pad}    {$items} = \$this->{$hydrate}({$batchRows}{$depth});";
                $index = $collection ? $this->scope->local('__batchIndex') . ' => ' : '';
                $lines[] = "{$pad}    foreach ({$batchRows} as {$index}{$batchRow}) {";
                $lines[] = "{$pad}        {$batchKey} = {$entityKey};";
                $lines[] = "{$pad}        if ({$batchKey} === null) {";
                $lines[] = "{$pad}            continue;";
                $lines[] = "{$pad}        }";
                array_push($lines, ...$this->renderBatchGrouping($relation, null, $pad . '        '));
                $lines[] = "{$pad}    }";
                $known = $collection ? ', ' . $this->scope->local('__knownOwners') : '';
                $lines[] = "{$pad}    unset({$batchRows}, {$items}{$known});";
            }
            $lines[] = "{$pad}    foreach ({$objects} as {$owner} => {$parents}) {";
            $group = "{$groups}[{$owner}] ?? []";
            if ($plan !== null) {
                $group = "array_values({$group})";
            }
            $lines[] = "{$pad}        {$value} = {$group};";
            if ($relation->kind === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "{$pad}        {$value} = {$value}[0] ?? null;";
            }
            $lines[] = "{$pad}        foreach ({$parents} as {$parent}) {";
            array_push($lines, ...$assignments->renderLink(
                $path, $parent, $value, $indent + 12, secondaryClient: $parentPlan->secondaryClient($relation),
            ));
            $lines[] = "{$pad}        }";
            $lines[] = "{$pad}    }";
            if ($cache !== null) {
                $lines[] = "{$pad}    foreach ({$storeRows} as {$key} => {$batchRows}) {";
                $lines[] = "{$pad}        \$this->l2CollectionCacheStoreRows({$literal}, {$key}, {$batchRows});";
                $lines[] = "{$pad}    }";
                $lines[] = "{$pad}    unset({$storeRows}, {$batchRows});";
            }
            $lines[] = "{$pad}}";
        }
        return $lines;
    }

    /** @return string[] */
    private function renderKeyedBatchLoop(BatchSelectPlan $relation, string $keys, string $pad): array
    {
        $method = $relation->batchSelectId;
        $chunk = $this->scope->local('__chunk');
        $owner = $this->scope->local('__owner');
        $batchRow = $this->scope->local('__row');
        $column = var_export(array_key_first($relation->columns), true);
        $select = $relation->composite
            ? "\$this->dataAccess->{$method}(...)"
            : "fn(array {$chunk}) => \$this->dataAccess->{$method}(array_column({$chunk}, {$column}))";
        $description = var_export($relation->description, true);
        $strategy = $relation->exactInteger ? 'integers' : 'positioned';
        $source = $relation->exactInteger
            ? '[' . implode(', ', array_map(static fn(string $name): string => var_export($name, true), $relation->columns)) . ']'
            : var_export($relation->positionColumn, true);
        return [
            "{$pad}foreach (\\Archetype\\Cache\\CollectionBatch::{$strategy}(",
            "{$pad}    {$keys}, {$relation->batchChunk}, {$source},",
            "{$pad}    {$select}, {$description},",
            "{$pad}) as {$owner} => {$batchRow}) {",
        ];
    }

    /** @return string[] */
    private function renderBatchCacheHits(?string $row, string $literal, string $keys, string $pad): array
    {
        $storeRows = $this->scope->local('__storeRows');
        $owner = $this->scope->local('__owner');
        $parameters = $this->scope->local('__params');
        $hit = $this->scope->local('__hit');
        $batchRow = $this->scope->local('__row');
        $lines = ["{$pad}{$storeRows} = [];"];
        $lines[] = "{$pad}if (\$this->l2CacheFactory !== null) {";
        $lines[] = "{$pad}    foreach ({$keys} as {$owner} => {$parameters}) {";
        $lines[] = "{$pad}        if (is_int({$owner})) {";
        $lines[] = "{$pad}            continue;";
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}        {$hit} = \$this->l2CollectionCacheLoadRows({$literal}, {$owner});";
        $lines[] = "{$pad}        if ({$hit} === false) {";
        $lines[] = "{$pad}            continue;";
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}        if ({$hit} === null) {";
        // Only misses can be published. Keep the requested key even for a verified empty list.
        $lines[] = "{$pad}            {$storeRows}[{$owner}] = [];";
        $lines[] = "{$pad}            continue;";
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}        unset({$keys}[{$owner}]);";
        $lines[] = "{$pad}        foreach ({$hit} as {$batchRow}) {";
        if ($row === null) {
            $lines[] = "{$pad}            {$this->scope->local('__knownOwners')}[] = {$owner};";
        }
        $lines[] = $row === null
            ? "{$pad}            {$this->scope->local('__batchRows')}[] = {$batchRow};"
            : "{$pad}            {$this->scope->local('__groups')}[{$owner}][] = {$row};";
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}    unset({$hit});";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return string[] */
    private function renderBatchGrouping(BatchSelectPlan $relation, ?string $hydrate, string $pad): array
    {
        $batchRow = $this->scope->local('__row');
        $owner = $this->scope->local('__owner');
        $groups = $this->scope->local('__groups');
        $entityKey = $this->scope->local('__entityKey');
        $items = $this->scope->local('__items');
        $storeRows = $this->scope->local('__storeRows');
        $lines = [];
        if ($relation->kind === RelationMapIr::KIND_ASSOCIATION) {
            $lines[] = "{$pad}{$owner} = " . RelationSelectRenderer::ownerKey($this->batchColumns($relation)) . ';';
        } elseif ($hydrate === null) {
            $lines[] = "{$pad}{$owner} = {$this->scope->local('__knownOwners')}[{$this->scope->local('__batchIndex')}];";
        }
        $lines[] = $hydrate !== null
            ? "{$pad}{$groups}[{$owner}][] = {$hydrate};"
            : "{$pad}{$groups}[{$owner}][{$entityKey}] = {$items}[{$entityKey}];";
        if ($relation->cacheId !== null) {
            $lines[] = "{$pad}if (isset({$storeRows}[{$owner}])) {";
            $lines[] = "{$pad}    {$storeRows}[{$owner}][] = {$batchRow};";
            $lines[] = "{$pad}}";
        }
        return $lines;
    }

    /** @return array<string, string> */
    private function batchColumns(BatchSelectPlan $relation): array
    {
        // A managed entity may already have a pending foreign-key edit. SQL owns membership.
        $batchRow = $this->scope->local('__row');
        $parts = [];
        foreach ($relation->columns as $param => $column) {
            $source = var_export($column, true);
            $error = var_export("Missing batch key column '{$column}' in '{$relation->batchSelectId}'", true);
            $parts[$param] = "{$batchRow}[{$source}] ?? throw new \\RuntimeException({$error})";
        }
        return $parts;
    }
}
