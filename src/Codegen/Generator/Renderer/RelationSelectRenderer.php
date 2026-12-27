<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\BatchSelectPlan;
use Archetype\Codegen\Planning\CompiledSelect;
use Archetype\Codegen\Planning\DirectSelectPlan;
use Archetype\Codegen\Planning\LazyRelationPlan;
use Archetype\Codegen\Planning\RelationLoad;
use Archetype\Codegen\Planning\RelationNode;
use Archetype\Codegen\Planning\RelationPlan;
use Archetype\Codegen\Planning\RelationSelect;

/** @internal Collect owner keys or load a secondary relation at its first occurrence. */
final readonly class RelationSelectRenderer
{
    private RelationAssignmentRenderer $assignments;

    public function __construct(
        private GeneratorContext $context,
        private IdentityMapRenderer $identityMapRenderer,
        private MethodScope $scope,
    ) {
        $this->assignments = new RelationAssignmentRenderer($scope);
    }

    /**
     * @param RelationSelect[] $selectRelations
     * @return string[]
     */
    public function renderState(array $selectRelations, int $indent): array
    {
        $pad = str_repeat(' ', $indent);
        $lines = [];
        foreach ($selectRelations as $path) {
            $relation = $path->load;
            if ($relation instanceof LazyRelationPlan) {
                continue;
            }
            if ($relation instanceof BatchSelectPlan) {
                $objectsVar = $this->scope->local('__relObjects' . $path->id);
                $keysVar = $this->scope->local('__relKeys' . $path->id);
                $lines[] = "{$pad}{$objectsVar} = [];";
                $lines[] = "{$pad}{$keysVar} = [];";
                continue;
            }

            $cacheVar = $this->scope->local('__relCache' . $path->id);
            $lines[] = "{$pad}{$cacheVar} = [];";
        }

        return $lines;
    }

    /** The join index can encounter the same owner more than once. Never silently pick the first key.
     * @return string[]
     */
    public function renderRepeatedOwner(RelationNode $node, string $entry, string $key, string $row, int $indent): array
    {
        $pad = str_repeat(' ', $indent);
        $lines = [];
        foreach ($node->selectRelations as $path) {
            $load = $path->load;
            if ($load->kind !== RelationMapIr::KIND_COLLECTION) {
                continue;
            }
            $seen = $this->scope->local('__relSeen' . $path->id) . "[{$key}]";
            $args = $nulls = $block = [];
            foreach ($load->columns as $name => $column) {
                $source = var_export($path->prefix . $column, true);
                $block[] = "{$pad}if (!array_key_exists({$source}, {$row})) {";
                $block[] = "{$pad}    throw new \\RuntimeException('Missing column: ' . {$source});";
                $block[] = "{$pad}}";
                $args[] = var_export($name, true) . " => {$row}[{$source}]";
                $nulls[] = "{$row}[{$source}] === null";
            }
            $params = '[' . implode(', ', $args) . ']';
            $parts = [];
            foreach ($load->argumentTypes as $param => $type) {
                $parts[] = var_export($param, true) . " => '{$type}'";
            }
            $types = '[' . implode(', ', $parts) . ']';
            $literal = var_export($load->cacheId ?? '', true);
            $address = "\\Archetype\\Cache\\CollectionCacheKey::encode({$literal}, {$params}, {$types})";
            $empty = implode(' || ', $nulls);
            $error = var_export("Conflicting owner arguments for collection '{$path->assignment->property}'", true);
            $block[] = "{$pad}if (!isset({$seen}) || {$seen} !== ({$empty} ? false : {$address})) {";
            $block[] = "{$pad}    throw new \\UnexpectedValueException({$error});";
            $block[] = "{$pad}}";
            array_push($lines, ...RelationAssignmentRenderer::forOwner($block, $path->ownerType, $entry, $indent));
        }
        return $lines;
    }

    /** @return string[] */
    public function renderForOwner(
        RelationNode $node,
        string $objVar,
        string $rowVar,
        int $indent,
        RelationPlan $plan,
        string $ownerKey,
    ): array {
        $pad = str_repeat(' ', $indent);
        $lines = [];
        foreach ($node->selectRelations as $path) {
            $start = count($lines);
            $relation = $path->load;
            $id = $path->id;
            $values = $arguments = $nulls = [];
            foreach ($relation->columns as $name => $column) {
                $source = var_export($path->prefix . $column, true);
                $value = $this->scope->fresh('__relVal' . $id . '_' . count($values));
                $lines[] = "{$pad}if (!array_key_exists({$source}, {$rowVar})) {";
                $lines[] = "{$pad}    throw new \\RuntimeException('Missing column: ' . {$source});";
                $lines[] = "{$pad}}";
                $lines[] = "{$pad}{$value} = {$rowVar}[{$source}];";
                $values[$name] = $value;
                $arguments[] = var_export($name, true) . " => {$value}";
                $nulls[] = "{$value} === null";
            }
            $params = '[' . implode(', ', $arguments) . ']';
            $lines[] = "{$pad}if (" . implode(' || ', $nulls) . ") {";
            $seen = $this->scope->local('__relSeen' . $id) . "[{$ownerKey}]";
            if ($relation->kind === RelationMapIr::KIND_COLLECTION) {
                $lines[] = "{$pad}    {$seen} = false;";
            }
            array_push($lines, ...$this->assignments->renderLink($path, $objVar, null, $indent + 4));
            $lines[] = "{$pad}} else {";
            $collection = $relation->kind === RelationMapIr::KIND_COLLECTION;
            $opaque = [];
            if ($collection) {
                foreach ($values as $name => $value) {
                    if (($relation->argumentTypes[$name] ?? null) === 'string') {
                        $opaque[] = "!is_scalar({$value})";
                    }
                }
            }
            if ($opaque !== []) {
                $skip = $this->scope->local('__opaque');
                $lines[] = "{$pad}    {$skip} = " . implode(' || ', $opaque) . ';';
            }
            foreach ($values as $name => $value) {
                $type = $relation->argumentTypes[$name] ?? null;
                if ($type !== null) {
                    $label = match ($type) {
                        'int' => 'integer',
                        'bool' => 'boolean',
                        default => $type,
                    };
                    $error = var_export("Expected {$label} key for {$relation->selectId}({$name})", true);
                    $exception = $type === 'float' ? '\\TypeError' : '\\UnexpectedValueException';
                    if (!$collection && $type === 'int') {
                        $invalid = "throw new \\UnexpectedValueException({$error});";
                        foreach (LookupRowRenderer::argument($type, $value, $invalid) as $line) {
                            $lines[] = "{$pad}    {$line}";
                        }
                    } elseif ($type === 'string') {
                        if ($collection && $relation instanceof LazyRelationPlan) {
                            $lines[] = "{$pad}    if (is_scalar({$value})) {";
                            $lines[] = "{$pad}        {$value} = (string){$value};";
                            $lines[] = "{$pad}    }";
                        } else {
                            $lines[] = "{$pad}    {$value} = (string){$value};";
                        }
                    } else {
                        $lines[] = "{$pad}    if (!is_{$type}({$value})) {";
                        $lines[] = "{$pad}        {$value} = \\Archetype\\Cache\\CollectionCacheKey::argument({$value}, '{$type}')"
                            . " ?? throw new {$exception}({$error});";
                        $lines[] = "{$pad}    }";
                    }
                } elseif ($relation->exactInteger) {
                    $error = var_export("Expected exactInteger input for {$relation->selectId}({$name})", true);
                    $lines[] = "{$pad}    if (!is_int({$value})) {";
                    $lines[] = "{$pad}        throw new \\UnexpectedValueException({$error});";
                    $lines[] = "{$pad}    }";
                }
            }

            $literal = var_export($relation->cacheId ?? '', true);
            $encoded = "\\Archetype\\Cache\\CollectionCacheKey::encode({$literal}, {$params})";
            if ($opaque !== []) {
                $encoded = "{$skip} ? null : {$encoded}";
            }
            $key = $this->scope->local('__relKey' . $id);
            $value = $this->scope->local('__relValue' . $id);
            if ($collection) {
                $lines[] = "{$pad}    {$seen} = {$encoded};";
            }
            if ($relation instanceof LazyRelationPlan) {
                $class = '\\' . $relation->proxyClass;
                $lines[] = "{$pad}    {$value} = {$class}::__lazyCreate();";
                $lines[] = "{$pad}    {$value}->__lazyInit(\$this, {$params}, {$objVar});";
                array_push($lines, ...$this->assignments->renderAssignment(
                    $objVar, $path->assignment, $value, $indent + 4,
                ));
            } elseif ($relation instanceof BatchSelectPlan) {
                $keyData = $relation->composite || $collection ? $params : reset($values);
                $keys = $this->scope->local('__relKeys' . $id);
                // Only opaque arguments use integer slots. Never deduplicate such occurrences.
                $index = $collection ? "{$seen} ?? count({$keys})" : self::ownerKey($values);
                $lines[] = "{$pad}    {$key} = {$index};";
                $lines[] = "{$pad}    {$keys}[{$key}] = {$keyData};";
                $lines[] = "{$pad}    {$this->scope->local('__relObjects' . $id)}[{$key}][] = {$objVar};";
            } elseif ($relation instanceof DirectSelectPlan) {
                $cache = $this->scope->local('__relCache' . $id);
                $args = implode(', ', $values);
                $statement = $this->context->mapping->select($relation->selectId);
                $method = $statement->id;
                $index = $collection ? "{$seen} ?? count({$cache})" : self::ownerKey($values);
                $lines[] = "{$pad}    {$key} = {$index};";
                if ($relation->cacheId !== null) {
                    $lines[] = "{$pad}    {$this->scope->local('__pendingList')} = null;";
                }
                $lines[] = "{$pad}    if (!array_key_exists({$key}, {$cache})) {";
                $depth = self::depthArguments($this->scope, $plan, $statement->relations, $relation, $pad . '        ', $lines);
                if ($relation->cacheId !== null) {
                    array_push($lines, ...$this->renderCachedCollectionSelectLoad(
                        $relation->cacheId, $statement, $args, $key, $value, $indent + 8, $depth,
                    ));
                    $lines[] = "{$pad}        {$cache}[{$key}] = {$value};";
                } elseif ($depth !== '') {
                    array_push($lines, ...$this->renderHydrateRows(
                        $statement, "\$this->dataAccess->{$method}({$args})", "{$cache}[{$key}]", $indent + 8, $depth,
                    ));
                } else {
                    $lines[] = "{$pad}        {$cache}[{$key}] = \$this->{$method}({$args});";
                    if ($statement->options->stream) {
                        $lines[] = "{$pad}        {$cache}[{$key}] = iterator_to_array({$cache}[{$key}], false);";
                    }
                }
                $lines[] = "{$pad}    }";
                $lines[] = "{$pad}    {$value} = {$cache}[{$key}];";
                array_push($lines, ...$this->assignments->renderLink(
                    $path, $objVar, $value, $indent + 4, secondaryClient: $plan->secondaryClient($relation),
                ));
                if ($relation->cacheId !== null) {
                    array_push($lines, ...$this->publish($relation->cacheId, $key, $indent + 4));
                }
            }
            $lines[] = "{$pad}}";
            if ($path->ownerType !== null) {
                $block = array_splice($lines, $start);
                array_push($lines, ...RelationAssignmentRenderer::forOwner($block, $path->ownerType, $objVar, $indent));
            }
        }
        return $lines;
    }

    /**
     * Check before SQL or a cache hit. Only the nested call advances this declaration's counter.
     * @param string[] $lines
     */
    public static function depthArguments(
        MethodScope $scope, RelationPlan $parent, ?RelationPlan $target, RelationLoad $load, string $pad, array &$lines,
    ): string {
        $arguments = '';
        foreach ($target->depths ?? [] as $key => $index) {
            if (!isset($parent->depths[$key])) {
                // A public-only root cannot have spent any depth yet. All limits are positive.
                $arguments .= $key === $load->depthKey ? ', 1' : ', 0';
                continue;
            }
            $value = $scope->local('__depth' . $index);
            if ($key === $load->depthKey) {
                $error = var_export("Relation '{$key}' exceeds maxDepth={$load->maxDepth}", true);
                $lines[] = "{$pad}if ({$value} >= {$load->maxDepth}) {";
                $lines[] = "{$pad}    throw new \\RuntimeException({$error});";
                $lines[] = "{$pad}}";
                $value .= ' + 1';
            }
            $arguments .= ", {$value}";
        }
        return $arguments;
    }

    /** @param array<string, string> $values SQL expressions in single-select parameter order. */
    public static function ownerKey(array $values): string
    {
        $parts = array_map(static fn(string $v): string => "(string)({$v})", $values);
        return count($parts) === 1 ? reset($parts) : 'serialize([' . implode(', ', $parts) . '])';
    }

    /** @return string[] */
    public function renderCachedCollectionSelectLoad(
        string $cacheId,
        CompiledSelect $statement,
        string $args,
        string $cacheKey,
        string $result,
        int $indent,
        string $depth = '',
    ): array {
        $data = $this->scope->local('__relData');
        $pad = str_repeat(' ', $indent);
        $relation = var_export($cacheId, true);
        $method = $statement->id;
        $pending = $this->scope->local('__pendingList');
        $miss = $this->scope->local('__listMiss');
        return [
            "{$pad}{$data} = is_string({$cacheKey}) ? \$this->l2CollectionCacheLoadRows({$relation}, {$cacheKey}) : false;",
            "{$pad}if (!is_array({$data})) {",
            "{$pad}    {$miss} = {$data} === null;",
            "{$pad}    {$data} = \$this->dataAccess->{$method}({$args});",
            "{$pad}    {$pending} = {$miss} ? {$data} : null;",
            "{$pad}}",
            ...$this->renderHydrateRows($statement, $data, $result, $indent, $depth),
        ];
    }

    /** @return list<string> */
    public function publish(string $cacheId, string $key, int $indent): array
    {
        $pending = $this->scope->local('__pendingList');
        $relation = var_export($cacheId, true);
        $pad = str_repeat(' ', $indent);
        return [
            "{$pad}if (isset({$pending})) {",
            "{$pad}    \$this->l2CollectionCacheStoreRows({$relation}, {$key}, {$pending});",
            "{$pad}    unset({$pending});",
            "{$pad}}",
        ];
    }

    /** @return list<string> */
    public function renderHydrateRows(
        CompiledSelect $statement, string $source, string $result, int $indent, string $depth = '',
    ): array {
        $itemRow = $this->scope->local('__itemRow');
        $relTx = $this->scope->local('__relTx');
        $hydrate = GeneratedNames::relationHydrator($statement->id);
        $pad = str_repeat(' ', $indent);
        if ($statement->relations !== null) {
            $call = "\$this->{$hydrate}({$source}{$depth})";
            $value = $statement->shareRows ? "array_values({$call})" : $call;
            return ["{$pad}{$result} = {$value};"];
        }
        $managed = $statement->rowTransaction;
        $args = $managed ? "{$itemRow}, {$relTx}" : $itemRow;
        $lines = $managed ? $this->identityMapRenderer->renderReadTransaction($statement, $relTx, $indent) : [];
        $lines[] = "{$pad}{$result} = [];";
        $lines[] = "{$pad}foreach ({$source} as {$itemRow}) {";
        $lines[] = "{$pad}    {$result}[] = \$this->{$hydrate}({$args});";
        $lines[] = "{$pad}}";
        return $lines;
    }
}
