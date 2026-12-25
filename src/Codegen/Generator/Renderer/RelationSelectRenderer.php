<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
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

    /** @return string[] */
    public function renderForOwner(
        RelationNode $node,
        string $objVar,
        string $rowVar,
        int $indent,
        RelationPlan $plan,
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
            array_push($lines, ...$this->assignments->renderLink($path, $objVar, null, $indent + 4));
            $lines[] = "{$pad}} else {";
            foreach ($values as $name => $value) {
                $type = $relation->argumentTypes[$name] ?? null;
                if ($type === 'int') {
                    $error = var_export("Expected integer key for {$relation->selectId}({$name})", true);
                    $invalid = "throw new \\UnexpectedValueException({$error});";
                    foreach (LookupRowRenderer::argument($type, $value, $invalid) as $line) {
                        $lines[] = "{$pad}    {$line}";
                    }
                } elseif ($type === 'string') {
                    $lines[] = "{$pad}    {$value} = (string){$value};";
                } elseif ($type === 'bool') {
                    $error = var_export("Expected boolean key for {$relation->selectId}({$name})", true);
                    $lines[] = "{$pad}    {$value} = match ({$value}) {";
                    $lines[] = "{$pad}        true, 1, '1' => true,";
                    $lines[] = "{$pad}        false, 0, '0' => false,";
                    $lines[] = "{$pad}        default => throw new \\UnexpectedValueException({$error}),";
                    $lines[] = "{$pad}    };";
                }
            }

            $key = $this->scope->local('__relKey' . $id);
            $value = $this->scope->local('__relValue' . $id);
            if ($relation instanceof LazyRelationPlan) {
                $class = '\\' . $relation->proxyClass;
                $lines[] = "{$pad}    {$value} = {$class}::__lazyCreate();";
                $lines[] = "{$pad}    {$value}->__lazyInit(\$this, {$params}, {$objVar});";
                array_push($lines, ...$this->assignments->renderAssignment(
                    $objVar, $path->assignment, $value, $indent + 4,
                ));
            } elseif ($relation instanceof BatchSelectPlan) {
                $keyData = $relation->composite ? $params : reset($values);
                $lines[] = "{$pad}    {$key} = " . self::ownerKey($values) . ';';
                $lines[] = "{$pad}    {$this->scope->local('__relKeys' . $id)}[{$key}] = {$keyData};";
                $lines[] = "{$pad}    {$this->scope->local('__relObjects' . $id)}[{$key}][] = {$objVar};";
            } elseif ($relation instanceof DirectSelectPlan) {
                $cache = $this->scope->local('__relCache' . $id);
                $args = implode(', ', $values);
                $statement = $this->context->mapping->select($relation->selectId);
                $method = $statement->id;
                $lines[] = "{$pad}    {$key} = " . self::ownerKey($values) . ';';
                $lines[] = "{$pad}    if (!array_key_exists({$key}, {$cache})) {";
                $depth = self::depthArguments($this->scope, $plan, $statement->relations, $relation, $pad . '        ', $lines);
                if ($relation->cacheId !== null) {
                    array_push($lines, ...$this->renderCachedCollectionSelectLoad(
                        $relation->cacheId, $statement, $args, $params, "{$cache}[{$key}]", $indent + 8, $depth,
                    ));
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
        string $params,
        string $result,
        int $indent,
        string $depth = '',
    ): array {
        $cacheKey = $this->scope->local('__relCacheKey');
        $data = $this->scope->local('__relData');
        $pad = str_repeat(' ', $indent);
        $relation = var_export($cacheId, true);
        $method = $statement->id;
        return [
            "{$pad}{$cacheKey} = \$this->l2CollectionCacheKey({$relation}, {$params});",
            "{$pad}{$data} = \$this->l2CollectionCacheLoadRows({$relation}, {$cacheKey});",
            "{$pad}if ({$data} === null) {",
            "{$pad}    {$data} = \$this->dataAccess->{$method}({$args});",
            "{$pad}    \$this->l2CollectionCacheStoreRows({$relation}, {$cacheKey}, {$data});",
            "{$pad}}",
            ...$this->renderHydrateRows($statement, $data, $result, $indent, $depth),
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
