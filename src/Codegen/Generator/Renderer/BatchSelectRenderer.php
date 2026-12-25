<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\BatchSelectPlan;
use Archetype\Codegen\Planning\RelationPlan;
use Archetype\Codegen\Planning\RelationSelect;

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
        $cacheKeys = $this->scope->local('__cacheKeys');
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
            $cache = $relation->cacheId;
            if ($cache !== null) {
                $literal = var_export($cache, true);
                array_push($lines, ...$this->renderBatchCacheHits($relation, $row, $literal, $keys, $pad . '    '));
            }
            $chunks = $relation->batchChunk !== null
                ? "array_chunk({$keys}, {$relation->batchChunk})"
                : "({$keys} === [] ? [] : [array_values({$keys})])";
            $lines[] = "{$pad}    foreach ({$chunks} as {$chunk}) {";
            $lines[] = "{$pad}        foreach (\$this->dataAccess->{$method}({$chunk}) as {$batchRow}) {";
            if ($plan === null) {
                array_push($lines, ...$this->renderBatchGrouping($relation, $method, $row, $pad . '            '));
                $lines[] = "{$pad}        }";
                $lines[] = "{$pad}    }";
            } else {
                // Nested relations use one index across all chunks and hits to coalesce joined rows.
                $hydrate = GeneratedNames::relationHydrator($method);
                $lines[] = "{$pad}            {$batchRows}[] = {$batchRow};";
                $lines[] = "{$pad}        }";
                $lines[] = "{$pad}    }";
                $entityKey = $this->context->renderInlineKeyExpr($batchRow, $plan->root->idColumns, '');
                $lines[] = "{$pad}    {$items} = \$this->{$hydrate}({$batchRows}{$depth});";
                $lines[] = "{$pad}    foreach ({$batchRows} as {$batchRow}) {";
                $lines[] = "{$pad}        {$batchKey} = {$entityKey};";
                $lines[] = "{$pad}        if ({$batchKey} === null) {";
                $lines[] = "{$pad}            continue;";
                $lines[] = "{$pad}        }";
                array_push($lines, ...$this->renderBatchGrouping($relation, $method, null, $pad . '        '));
                $lines[] = "{$pad}    }";
                $lines[] = "{$pad}    unset({$batchRows}, {$items});";
            }
            if ($cache !== null) {
                $lines[] = "{$pad}    foreach ({$cacheKeys} as {$owner} => {$key}) {";
                $lines[] = "{$pad}        \$this->l2CollectionCacheStoreRows({$literal}, {$key}, {$storeRows}[{$owner}] ?? []);";
                $lines[] = "{$pad}    }";
                $lines[] = "{$pad}    unset({$storeRows}, {$cacheKeys});";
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
            $lines[] = "{$pad}}";
        }
        return $lines;
    }

    /** @return string[] */
    private function renderBatchCacheHits(
        BatchSelectPlan $relation,
        ?string $row,
        string $literal,
        string $keys,
        string $pad,
    ): array {
        $parameters = $this->scope->local('__params');
        $cacheKeys = $this->scope->local('__cacheKeys');
        $storeRows = $this->scope->local('__storeRows');
        $owner = $this->scope->local('__owner');
        $key = $this->scope->local('__key');
        $hit = $this->scope->local('__hit');
        $batchRow = $this->scope->local('__row');
        $batchRows = $this->scope->local('__batchRows');
        $groups = $this->scope->local('__groups');
        $params = $relation->composite
            ? $parameters
            : '[' . var_export(array_key_first($relation->columns), true) . " => {$parameters}]";
        $lines = [
            "{$pad}{$cacheKeys} = {$storeRows} = [];",
            "{$pad}if (\$this->l2CollectionCacheReadPersister({$literal}) !== null) {",
            "{$pad}    foreach ({$keys} as {$owner} => {$parameters}) {",
            "{$pad}        {$key} = \$this->l2CollectionCacheKey({$literal}, {$params});",
            "{$pad}        {$hit} = \$this->l2CollectionCacheLoadRows({$literal}, {$key});",
            "{$pad}        if ({$hit} === null) {",
            "{$pad}            {$cacheKeys}[{$owner}] = {$key};",
            "{$pad}            continue;",
            "{$pad}        }",
            "{$pad}        unset({$keys}[{$owner}]);",
        ];
        $lines[] = "{$pad}        foreach ({$hit} as {$batchRow}) {";
        $lines[] = $row === null
            ? "{$pad}            {$batchRows}[] = {$batchRow};"
            : "{$pad}            {$groups}[{$owner}][] = {$row};";
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}    unset({$hit});";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return string[] */
    private function renderBatchGrouping(BatchSelectPlan $relation, string $method, ?string $hydrate, string $pad): array
    {
        $batchRow = $this->scope->local('__row');
        $owner = $this->scope->local('__owner');
        $groups = $this->scope->local('__groups');
        $entityKey = $this->scope->local('__entityKey');
        $items = $this->scope->local('__items');
        $cacheKeys = $this->scope->local('__cacheKeys');
        $storeRows = $this->scope->local('__storeRows');
        // A managed entity may already have a pending foreign-key edit. SQL owns membership.
        $parts = [];
        foreach ($relation->columns as $param => $column) {
            $source = var_export($column, true);
            $error = var_export("Missing batch key column '{$column}' in '{$method}'", true);
            $parts[$param] = "{$batchRow}[{$source}] ?? throw new \\RuntimeException({$error})";
        }
        $lines = ["{$pad}{$owner} = " . RelationSelectRenderer::ownerKey($parts) . ';'];
        $lines[] = $hydrate !== null
            ? "{$pad}{$groups}[{$owner}][] = {$hydrate};"
            : "{$pad}{$groups}[{$owner}][{$entityKey}] = {$items}[{$entityKey}];";
        if ($relation->cacheId !== null) {
            $lines[] = "{$pad}if (isset({$cacheKeys}[{$owner}])) {";
            $lines[] = "{$pad}    {$storeRows}[{$owner}][] = {$batchRow};";
            $lines[] = "{$pad}}";
        }
        return $lines;
    }
}
