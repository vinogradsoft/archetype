<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Planning\LinkAction;
use Archetype\Codegen\Planning\OwnedBatchWriteStep;
use Archetype\Codegen\Planning\OwnedChildWriteStep;
use Archetype\Codegen\Planning\RelationWritePlan;
use Archetype\Codegen\Planning\RelationWriteStep;
use Archetype\Codegen\Planning\RelationWriteTarget;
use Archetype\Codegen\Planning\SnapshotAction;

/** @internal Owned children, orphan removals and link table operations in planned order. */
final readonly class RelationWriteRenderer
{
    public function __construct(
        private GeneratorContext $context,
        private MappedStateRenderer $access,
        private RelationWritePlan $plan,
        private WriteStateRenderer $state,
    ) {}

    /**
     * @return string[]
     */
    private function renderBatchChunkCall(
        string $itemsVar,
        string $callable,
        int $chunkSize,
        int $counter,
        int $indent = 0
    ): array {
        $pad = str_repeat('    ', $indent);
        $chunkVar = $this->state->scope->fresh('__chunk' . $counter);
        $countVar = $this->state->scope->fresh('__chunkCount' . $counter);
        $itemVar = $this->state->scope->fresh('__chunkItem' . $counter);
        $lines = [];
        $lines[] = "{$pad}if (is_iterable({$itemsVar})) {";
        $lines[] = "{$pad}    {$chunkVar} = [];";
        $lines[] = "{$pad}    {$countVar} = 0;";
        $lines[] = "{$pad}    foreach ({$itemsVar} as {$itemVar}) {";
        $lines[] = "{$pad}        {$chunkVar}[] = {$itemVar};";
        $lines[] = "{$pad}        {$countVar}++;";
        $lines[] = "{$pad}        if ({$countVar} === {$chunkSize}) {";
        $lines[] = "{$pad}            {$callable}({$chunkVar});";
        $lines[] = "{$pad}            {$chunkVar} = [];";
        $lines[] = "{$pad}            {$countVar} = 0;";
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}    if ({$chunkVar} !== []) {";
        $lines[] = "{$pad}        {$callable}({$chunkVar});";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return list<string> */
    private function renderOwnedBatch(
        MapperIr $mapper,
        OwnedBatchWriteStep $step,
        string $items,
        int $counter,
    ): array {
        $id = $step->statementId;
        $statement = $this->context->mapping->dml($id);
        $method = $statement->helper ?? $id;
        if ($step->snapshot === SnapshotAction::NONE) {
            return $this->renderBatchChunkCall($items, '$this->' . $method, $step->chunkSize, $counter);
        }
        $target = $step->target->map;
        $client = $statement->client;
        $insert = $step->snapshot === SnapshotAction::REPLACE;
        $merge = $step->snapshot === SnapshotAction::MERGE;
        $save = $insert || $merge;
        $lines = [
            '$__writeChunk = function (array $__items): void {',
            '    $__prepared = [];',
            '    foreach ($__items as $entity) {',
            ...$this->renderChildGuard($step->relation, $step->target, '$entity', '        '),
        ];
        $state = $this->state->forClosure('__items');
        $prepare = $state->renderWriteIdentity($mapper, $target, '$entity', forUpdate: $merge);
        $tuple = '$__key';
        if ($save) {
            if ($insert) {
                $snapshot = $this->context->methods($target)->snapshot;
                $prepare[] = "\$__writeSnapshot = \$this->{$snapshot}(\$entity);";
            }
            $tuple .= ', $entity, $__writeSnapshot';
            if (!$insert) {
                $tuple .= ', $__managed';
            }
            if (count($target->getIdProperties()) === 1) {
                $tuple .= ', $__keyPart0';
            }
        }
        foreach ($prepare as $line) {
            $lines[] = '        ' . $line;
        }
        $lines[] = '        if ($__key === null) {';
        $lines[] = "            throw new \\RuntimeException('Missing child identifier for {$id}');";
        $lines[] = '        }';
        if ($step->checkDuplicateIds) {
            $lines[] = '        if (isset($__prepared[$__key])) {';
            $lines[] = "            throw new \\RuntimeException('Duplicate child identifier for {$id}');";
            $lines[] = '        }';
        }
        $lines[] = "        \$__prepared[\$__key] = [{$tuple}];";
        $lines[] = '    }';
        $lines[] = "    \$this->{$method}(\$__items);";
        $lines[] = '    $__tx = ' . $state->transactionExpr($client) . ';';
        $lines[] = "    foreach (\$__prepared as [{$tuple}]) {";
        $sync = $save
            ? array_merge(
                $state->renderWriteKeyCheck($mapper, $target),
                $state->renderStoredIdentity(
                    $mapper, $target, $client, $insert,
                    $step->mask === null ? 'null' : WriteStateRenderer::renderFieldMask($step->mask),
                ),
            )
            : $state->renderIdentityEviction($target, $client);
        foreach ($sync as $line) {
            $lines[] = '        ' . $line;
        }
        $lines[] = '    }';
        $lines[] = '};';
        return array_merge($lines, $this->renderBatchChunkCall($items, '$__writeChunk', $step->chunkSize, $counter));
    }

    public function renderOrphanRemovalMethod(
        MapperIr $mapper,
        string $methodName,
        OwnedBatchWriteStep|OwnedChildWriteStep $step,
    ): string {
        if ($step instanceof OwnedBatchWriteStep) {
            $lines = $this->renderOwnedBatch($mapper, $step, '$items', 1);
        } else {
            $lines = [];
            $lines[] = "foreach (\$items as \$item) {";
            $lines[] = "    if (\$item === null) {";
            $lines[] = "        continue;";
            $lines[] = "    }";
            array_push($lines, ...$this->renderChildWrite($step, '$item', '    '));
            $lines[] = "}";
        }

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}(iterable \$items): void
    {
{$body}
    }
PHP;
    }

    public function renderOrphanRemovalByOwnerMethod(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        string $methodName,
        RelationWriteStep $step,
    ): string {
        $ownerType = '\\' . ltrim($ownerMap->getType(), '\\');
        $ownerVar = '$owner';

        $lines = array_merge(
            $this->state->renderWriteIdentity($mapper, $ownerMap, $ownerVar),
            $this->renderRelationStatementCall($mapper, $step, $ownerMap, $ownerVar)
        );
        if ($step->snapshot === SnapshotAction::EVICT_TYPE) {
            $target = $step->target->map;
            $client = $this->context->mapping->dml($step->statementId)->client;
            $lines[] = '$__tx = ' . $this->state->transactionExpr($client) . ';';
            array_push($lines, ...$this->state->renderIdentityEviction($target, $client, null));
        }
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$ownerType} \$owner): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param list<OwnedBatchWriteStep|OwnedChildWriteStep> $steps
     * @return string[]
     */
    public function renderOwnedRelations(MapperIr $mapper, ResultMapIr $owner, array $steps): array
    {
        $lines = [];
        foreach ($steps as $index => $step) {
            $relation = $step->relation;
            $counter = $index + 1;
            $relVar = $this->state->scope->fresh('__rel' . $counter);
            $read = $this->state->renderReadExpr($mapper, $owner, '$entity', $relation->getProperty());
            $lines[] = "{$relVar} = {$read};";
            if ($step instanceof OwnedBatchWriteStep) {
                array_push($lines, ...$this->renderOwnedBatch($mapper, $step, $relVar, $counter));
                continue;
            }
            if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "if ({$relVar} !== null) {";
                array_push($lines, ...$this->renderChildWrite($step, $relVar, '    '));
                $lines[] = '}';
                continue;
            }
            $itemVar = $this->state->scope->fresh('__item' . $counter);
            $lines[] = "if (is_iterable({$relVar})) {";
            $lines[] = "    foreach ({$relVar} as {$itemVar}) {";
            $lines[] = "        if ({$itemVar} === null) {";
            $lines[] = '            continue;';
            $lines[] = '        }';
            array_push($lines, ...$this->renderChildWrite($step, $itemVar, '        '));
            $lines[] = '    }';
            $lines[] = '}';
        }
        return $lines;
    }

    /** @return list<string> */
    private function renderChildGuard(
        RelationMapIr $relation,
        RelationWriteTarget $target,
        string $child,
        string $pad = '',
    ): array {
        $types = array_map(static fn(string $type): string => '\\' . $type . '::class', $target->types);
        $invalid = count($types) === 1
            ? "{$child}::class !== {$types[0]}"
            : "!in_array({$child}::class, [" . implode(', ', $types) . '], true)';
        $lines = [];
        $branch = 'if';
        if ($target->lazyKey !== null) {
            $proxy = '\\' . $this->context->mapping->lazy[$target->lazyKey]->proxyClass;
            $lines[] = "{$pad}if ({$child} instanceof {$proxy}) {";
            $lines[] = "{$pad}    {$child}->__lazyLoad();";
            $branch = '} elseif';
        }
        $lines[] = "{$pad}{$branch} (!is_object({$child}) || {$invalid}) {";
        $lines[] = "{$pad}    throw new \\UnexpectedValueException('Invalid child for {$relation->getProperty()}');";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return list<string> */
    private function renderChildWrite(OwnedChildWriteStep $step, string $child, string $pad): array
    {
        $lines = $this->renderChildGuard($step->relation, $step->target, $child, $pad);
        $lines[] = "{$pad}\$this->{$step->method}({$child});";
        return $lines;
    }

    /** @return string[] */
    public function renderDetachRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        foreach ($this->plan->detach as $index => $step) {
            $counter = $index + 1;
            if ($step instanceof OwnedBatchWriteStep) {
                $relVar = $this->state->scope->fresh('__rel' . $counter);
                $read = $this->state->renderReadExpr($mapper, $resultMap, $entityVar, $step->relation->getProperty());
                $lines[] = "{$relVar} = {$read};";
                array_push($lines, ...$this->renderOwnedBatch($mapper, $step, $relVar, $counter));
            } else {
                array_push($lines, ...$this->renderRelationStatementLoop($mapper, $resultMap, $step, $entityVar, $counter));
            }
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    public function renderLinkInsertRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        foreach ($this->plan->links as $index => ['link' => $step]) {
            array_push($lines, ...$this->renderRelationStatementLoop(
                $mapper, $resultMap, $step, $entityVar, $index + 1,
            ));
        }
        return $lines;
    }

    /** @return array{list<string>, list<string>} */
    public function renderLinkUpdateRelations(MapperIr $mapper, ResultMapIr $map, string $owner): array
    {
        $prepare = $writes = [];
        foreach ($this->plan->linkUpdates as $step) {
            $operation = $step->operation;
            $input = $this->state->scope->local('__links' . $step->position);
            if ($step->action === LinkAction::ReadAndValidate) {
                $target = $operation->target ?? throw new \LogicException('Missing link target');
                $read = $this->state->renderReadExpr($mapper, $map, $owner, $operation->relation->getProperty());
                array_push($prepare, ...$this->renderReplacementInput($operation->relation, $target, $read, $input));
            } elseif ($step->action === LinkAction::UnlinkByOwner) {
                array_push($writes, ...$this->renderRelationStatementCall($mapper, $operation, $map, $owner));
                array_push($writes, ...$this->state->renderWriteKeyCheck($mapper, $map));
            } else {
                array_push($writes, ...$this->renderRelationStatementLoop(
                    $mapper, $map, $operation, $owner, $step->position, $step->prepared ? $input : null,
                ));
            }
        }
        return [$prepare, $writes];
    }

    /** @return list<string> */
    private function renderReplacementInput(
        RelationMapIr $relation,
        RelationWriteTarget $target,
        string $read,
        string $input
    ): array {
        $collection = $relation->getKind() === RelationMapIr::KIND_COLLECTION;
        $property = $relation->getProperty();
        $lines = ["{$input} = [];"];
        if ($collection) {
            $lines[] = "\$__source = {$read};";
            $lines[] = 'if (!is_iterable($__source)) {';
            $lines[] = "    throw new \\UnexpectedValueException('Expected an iterable for link collection {$property}');";
            $lines[] = '}';
            $lines[] = 'foreach ($__source as $__child) {';
        } else {
            $lines[] = "if ((\$__child = {$read}) !== null) {";
        }
        foreach ($this->renderRelationTarget($relation, $target, '$__child') as $line) {
            $lines[] = '    ' . $line;
        }
        $keyed = $target->map->getIdProperties() !== [];
        $lines[] = "    {$input}[] = " . ($keyed ? '[$__child, $__childKey];' : '$__child;');
        $lines[] = '}';
        if ($collection && $keyed) {
            // A generator can mutate an earlier object while advancing to the next item.
            $lines[] = "foreach ({$input} as [\$__child, \$__childKey]) {";
            foreach ($this->renderRelationKeyCheck($target->map, '$__child') as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = '}';
        }
        return $lines;
    }

    private function relationKeyExpr(ResultMapIr $map, string $child): string
    {
        $parts = [];
        foreach ($map->getIdProperties() as $id) {
            $parts[] = $this->access->renderMappedRead($map, $child, $id);
        }
        $value = count($parts) === 1 ? $parts[0] : '[' . implode(', ', $parts) . ']';
        return "\\Archetype\\Mapper\\IdentityKey::encode({$value})";
    }

    /** @return list<string> */
    private function renderRelationTarget(
        RelationMapIr $relation,
        RelationWriteTarget $target,
        string $child
    ): array {
        $lines = $this->renderChildGuard($relation, $target, $child);
        $property = $relation->getProperty();
        if ($target->map->getIdProperties() !== []) {
            $identity = $this->context->identityTypeLiteral($target->map);
            $lines[] = '$__childKey = ' . $this->relationKeyExpr($target->map, $child) . ';';
            $lines[] = 'if ($__childKey === null) {';
            $lines[] = "    throw new \\UnexpectedValueException('Missing relation target identifier for {$property}');";
            $lines[] = '}';
            $lines[] = "\$this->identityStore->managedForWrite({$identity}, \$__childKey, {$child});";
        }
        return $lines;
    }

    /** @return list<string> */
    private function renderRelationKeyCheck(ResultMapIr $target, string $child): array
    {
        $key = $this->relationKeyExpr($target, $child);
        return [
            "if (\$__childKey !== {$key}) {",
            "    throw new \\RuntimeException('Relation target identifier changed during write for ' . {$child}::class);",
            '}',
        ];
    }

    /**
     * @return string[]
     */
    public function renderLinkDeleteRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        $counter = 0;
        foreach ($this->plan->links as ['unlinkByOwner' => $byOwner, 'unlink' => $unlink]) {
            if ($byOwner !== null) {
                array_push($lines, ...$this->renderRelationStatementCall($mapper, $byOwner, $resultMap, $entityVar));
            } elseif ($unlink !== null) {
                array_push($lines, ...$this->renderRelationStatementLoop(
                    $mapper, $resultMap, $unlink, $entityVar, ++$counter,
                ));
            }
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderRelationStatementLoop(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationWriteStep $step,
        string $ownerVar,
        int $counter,
        ?string $input = null
    ): array {
        $relation = $step->relation;
        $target = $step->target?->map;
        $client = $this->context->mapping->dml($step->statementId)->client;
        if (!$step->needsChild) {
            $lines = $this->renderRelationStatementCall($mapper, $step, $ownerMap, $ownerVar);
            if ($step->snapshot === SnapshotAction::EVICT_TYPE) {
                $lines[] = '$__tx = ' . $this->state->transactionExpr($client) . ';';
                array_push($lines, ...$this->state->renderIdentityEviction($target, $client, null));
            }
            return $lines;
        }
        if ($target === null) {
            throw new \LogicException('Missing target for a planned relation argument');
        }
        $relVar = $this->state->scope->fresh('__rel' . $counter);
        $single = $input === null && $relation->getKind() === RelationMapIr::KIND_ASSOCIATION;
        $childVar = $single ? $relVar : $this->state->scope->fresh('__item' . $counter);
        [$lines, $perChild, $argsList] = $this->renderRelationArguments(
            $mapper, $step, $ownerMap, $ownerVar, $childVar, $counter,
        );
        $method = $step->method;
        $call = [];
        if ($input !== null) {
            $item = $childVar;
            if ($target->getIdProperties() !== []) {
                $item = "[{$childVar}, \$__childKey]";
                $call = $this->renderRelationKeyCheck($target, $childVar);
            }
            $lines[] = "foreach ({$input} as {$item}) {";
        } else {
            $call = $this->renderRelationTarget($relation, $step->target, $childVar);
            $lines[] = $relVar . ' = ' . $this->state->renderReadExpr($mapper, $ownerMap, $ownerVar, $relation->getProperty()) . ';';
            if ($single) {
                $lines[] = "if ({$relVar} !== null) {";
            } else {
                $lines[] = "if (is_iterable({$relVar})) {";
                $lines[] = "    foreach ({$relVar} as {$childVar}) {";
                $lines[] = "        if ({$childVar} === null) {";
                $lines[] = '            continue;';
                $lines[] = '        }';
            }
        }
        array_push($call, ...$perChild);
        $call[] = "\$this->{$method}({$argsList});";
        if ($step->snapshot === SnapshotAction::EVICT) {
            $call[] = '$__tx = ' . $this->state->transactionExpr($client) . ';';
            array_push($call, ...$this->state->renderIdentityEviction($target, $client, '$__childKey'));
        }
        array_push($call, ...$this->state->renderWriteKeyCheck($mapper, $ownerMap));
        $nested = !$single && $input === null;
        $pad = $nested ? '        ' : '    ';
        foreach ($call as $line) {
            $lines[] = $pad . $line;
        }
        if ($nested) {
            $lines[] = '    }';
        }
        $lines[] = '}';
        return $lines;
    }

    /** @return string[] */
    private function renderRelationStatementCall(
        MapperIr $mapper,
        RelationWriteStep $step,
        ResultMapIr $owner,
        string $ownerVar,
    ): array {
        [, $setup, $argsList] = $this->renderRelationArguments($mapper, $step, $owner, $ownerVar);
        return [...$setup, "\$this->{$step->method}({$argsList});"];
    }

    /** @return array{list<string>,list<string>,string} Before the loop, before each call, and the arguments. */
    private function renderRelationArguments(
        MapperIr $mapper,
        RelationWriteStep $step,
        ResultMapIr $owner,
        string $ownerVar,
        ?string $childVar = null,
        int $counter = 0,
    ): array {
        $setup = $variables = $expressions = [];
        foreach ($step->arguments as $name => ['child' => $child, 'property' => $property]) {
            $map = $child ? $step->target->map : $owner;
            $object = $child ? $childVar : $ownerVar;
            $value = $property === null ? $object : $this->state->renderReadExpr($mapper, $map, $object, $property);
            if (!$child && $childVar !== null) {
                $var = $this->state->scope->fresh('__arg' . $counter . '_' . count($setup));
                $setup[] = "{$var} = {$value};";
                $variables[$name] = $var;
            } elseif ($property !== null) {
                $expressions[$name] = $value;
            } else {
                $variables[$name] = $value;
            }
        }
        $parameters = $this->context->parameters($this->context->mapping->dml($step->statementId));
        [$perCall, $args] = $parameters->graphArguments($this->state->scope, $variables, $expressions);
        return [$setup, $perCall, $args];
    }
}
