<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Planning\CollectionPlan;
use Archetype\Codegen\Planning\PropertyAssignment;
use Archetype\Codegen\Planning\RelationNode;
use Archetype\Codegen\Planning\RelationSelect;

/** Apply back-references before the owner setter and track both sides in the read transaction. */
final readonly class RelationAssignmentRenderer
{
    public function __construct(private MethodScope $scope) {}

    /**
     * @param string[] $block
     * @return string[]
     */
    public static function forOwner(array $block, ?string $type, string $owner, int $indent): array
    {
        if ($type === null) {
            return $block;
        }
        $pad = str_repeat(' ', $indent);
        $class = '\\' . ltrim($type, '\\');
        return [
            "{$pad}if ({$owner}::class === {$class}::class) {",
            ...array_map(static fn(string $line): string => '    ' . $line, $block),
            "{$pad}}",
        ];
    }

    /**
     * @param ?string $value PHP expression for the loaded value, or null for an absent owner key.
     * @return string[]
     */
    public function renderLink(
        RelationNode|RelationSelect $path,
        string $owner,
        ?string $value,
        int $indent,
        ?string $secondaryClient = null,
    ): array {
        $relation = $path instanceof RelationNode ? $path : $path->load;
        $pad = str_repeat(' ', $indent);
        $lines = [];
        $source = null;
        if ($secondaryClient !== null) {
            $source = $this->scope->local('__sourceTx' . $path->id);
            $client = var_export($secondaryClient, true);
            $lines[] = "{$pad}{$source} ??= \$this->dataAccess->transactionExecutor({$client});";
        }
        $collection = $relation->kind === RelationMapIr::KIND_COLLECTION;
        if ($value !== null && $relation->backref !== null) {
            $item = $collection ? $this->scope->local('relItem' . $path->id) : $value;
            $lines[] = $collection
                ? "{$pad}foreach ({$value} as {$item}) {"
                : "{$pad}if ({$value} !== null) {";
            array_push($lines, ...$this->renderAssignment(
                $item, $relation->backref, $owner, $indent + 4, $source,
                exclusive: $collection && $path instanceof RelationSelect,
            ));
            $lines[] = "{$pad}}";
        }
        if ($relation->collection !== null) {
            $class = '\\' . ltrim($relation->collection->class, '\\');
            $collectionVar = $this->scope->local('__collection');
            $lines[] = "{$pad}{$collectionVar} = new {$class}();";
            if ($value !== null) {
                array_push($lines, ...$this->renderCollectionFill($relation->collection, $collectionVar, $value, $indent));
            }
            $value = $collectionVar;
        }
        $value ??= $collection ? '[]' : 'null';
        array_push($lines, ...$this->renderAssignment(
            $owner, $path->assignment ?? throw new \LogicException('Missing link assignment'), $value, $indent, $source,
        ));
        return $lines;
    }

    /** @return list<string> */
    public function renderCollectionFill(CollectionPlan $plan, string $collection, string $items, int $indent = 0): array
    {
        $pad = str_repeat(' ', $indent);
        if ($plan->writer === 'merge') {
            $lines = ["{$pad}if ({$items} !== []) {"];
            if ($plan->byReference) {
                // A batch can supply the same rows to several owners.
                $copy = $this->scope->local('__mergeItems');
                $lines[] = "{$pad}    {$copy} = {$items};";
                $items = $copy;
            }
            $lines[] = "{$pad}    {$collection}->merge({$items});";
            if ($plan->byReference) {
                $lines[] = "{$pad}    unset({$items});";
            }
            $lines[] = "{$pad}}";
            return $lines;
        }

        $item = $this->scope->local('__collectionItem');
        $key = $this->scope->local('__collectionKey');
        $entry = $plan->writer === 'add' ? $item : "{$key} => {$item}";
        $call = match ($plan->writer) {
            'add' => "{$collection}->add({$item});",
            'set' => "{$collection}->set({$key}, {$item});",
            'offset' => "{$collection}[{$key}] = {$item};",
        };
        $lines = ["{$pad}foreach ({$items} as {$entry}) {", "{$pad}    {$call}"];
        if ($plan->byReference) {
            // A writer may keep a reference to this iteration's key or value.
            $args = $plan->writer === 'add' ? $item : "{$key}, {$item}";
            $lines[] = "{$pad}    unset({$args});";
        }
        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return list<string> */
    public function renderAssignment(
        string $objVar,
        PropertyAssignment $assignment,
        string $valueExpr,
        int $indent,
        ?string $source = null,
        bool $lazyLoad = false,
        bool $exclusive = false,
    ): array {
        $pad = str_repeat(' ', $indent);
        $propExpr = var_export($assignment->property, true);
        $readTx = $this->scope->local('__readTx');
        $transactions = [$readTx => "{$readTx} !== null"];
        if (!$lazyLoad) {
            $transactions[$readTx] .= " && !isset({$this->scope->local('__newOwners')}[spl_object_id({$objVar})])";
        }
        if ($source !== null) {
            $transactions[$source] = "{$source} !== {$readTx}";
        }
        $lines = [];
        if ($exclusive) {
            $existing = $this->scope->local('__linkedParent');
            $error = var_export("Conflicting collection owners for backref '{$assignment->property}'", true);
            $lines[] = "{$pad}{$existing} = \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$objVar}, {$propExpr});";
            $lines[] = "{$pad}if ({$existing} !== null && {$existing} !== {$valueExpr}) {";
            $lines[] = "{$pad}    throw new \\UnexpectedValueException({$error});";
            $lines[] = "{$pad}}";
        }
        foreach ($transactions as $tx => $condition) {
            $lines[] = "{$pad}if ({$condition}) {";
            $lines[] = "{$pad}    \$this->identityStore->trackRelation({$tx}, {$objVar}, {$propExpr}, {$valueExpr});";
            $lines[] = "{$pad}}";
        }
        array_push($lines, ...MappedStateRenderer::renderAssignment($this->scope, $assignment, $objVar, $valueExpr, $pad));
        $secondary = $source === null ? '' : ", {$source}";
        $lines[] = "{$pad}\$this->snapshotStore->recordRelation({$objVar}, {$propExpr}, {$readTx}{$secondary});";
        return $lines;
    }
}
