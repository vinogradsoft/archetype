<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\LinkAction;
use Archetype\Codegen\Planning\MapperReadPlan;
use Archetype\Codegen\Planning\MapperWritePlan;
use Archetype\Codegen\Planning\RelationQuery;
use Archetype\Codegen\Planning\RelationWriteStep;

/** @internal Owned children, orphan removals and link table operations in planned order. */
final readonly class RelationWriteRenderer
{
    private const int DEFAULT_BATCH_CHUNK = 1000;

    public function __construct(
        private GeneratorContext $context,
        private MappedStateRenderer $access,
        private MapperWritePlan $plan,
        private WriteStateRenderer $state,
        private MapperReadPlan $reads,
    ) {}

    private function batchChunkSize(RelationMapIr $relation): int
    {
        return $relation->getBatchChunk() ?? self::DEFAULT_BATCH_CHUNK;
    }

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

    /**
     * @param array<string, true>|null $mask Known assignments for an updateBatch.
     * @return string[]
     */
    private function renderOwnedBatch(
        MapperIr $mapper,
        ResultMapIr $owner,
        RelationMapIr $relation,
        string $items,
        string $id,
        int $counter,
        ?array $mask = null
    ): array {
        $target = $mapper->relationTarget($relation);
        $size = $this->batchChunkSize($relation);
        $method = $this->plan->graph->dmlMethod($id);
        if ($target === null || $target->getIdProperties() === []) {
            return $this->renderBatchChunkCall($items, '$this->' . $method, $size, $counter);
        }
        $statement = $mapper->getStatement($id) ?? throw new \LogicException("Unknown batch statement '{$id}'");
        $client = $statement->getClient();
        $insert = $statement->getKind() === StatementIr::KIND_INSERT;
        $save = $insert || $mask !== null;
        $lines = [
            '$__writeChunk = function (array $__items): void {',
            '    $__prepared = [];',
            '    foreach ($__items as $entity) {',
            ...$this->renderChildGuard($mapper, $owner, $relation, '$entity', '        '),
        ];
        $state = $this->state->forClosure('__items');
        $prepare = $state->renderWriteIdentity($mapper, $target, '$entity', forUpdate: $mask !== null);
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
        if ($statement->getKind() !== StatementIr::KIND_DELETE) {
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
                $state->renderStoredIdentity($mapper, $target, $client, $insert, $mask === null ? 'null' : WriteStateRenderer::renderFieldMask($mask))
            )
            : $state->renderIdentityEviction($target, $client);
        foreach ($sync as $line) {
            $lines[] = '        ' . $line;
        }
        $lines[] = '    }';
        $lines[] = '};';
        return array_merge($lines, $this->renderBatchChunkCall($items, '$__writeChunk', $size, $counter));
    }

    public function renderOrphanRemovalMethod(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation,
        ?ResultMapIr $targetMap
    ): string {
        $methodName = GeneratedNames::orphanRemoval($ownerMap->getType(), $relation->getProperty());
        $deleteBatchId = $relation->getDeleteBatchId();

        $lines = [];
        if ($deleteBatchId !== null) {
            $lines = array_merge(
                $lines,
                $this->renderOwnedBatch($mapper, $ownerMap, $relation, '$items', $deleteBatchId, 1)
            );
        } else {
            if ($targetMap === null) {
                throw new \RuntimeException(
                    "Orphan removal for '{$relation->getProperty()}' requires delete or deleteBatch"
                );
            }
            $lines[] = "foreach (\$items as \$item) {";
            $lines[] = "    if (\$item === null) {";
            $lines[] = "        continue;";
            $lines[] = "    }";
            array_push($lines, ...$this->renderChildWrite(
                $mapper, $ownerMap, $relation, $targetMap, StatementIr::KIND_DELETE, '$item', '    '
            ));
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
        RelationWriteStep $step,
    ): string {
        $relation = $step->relation;
        $methodName = GeneratedNames::orphanRemoval($ownerMap->getType(), $relation->getProperty(), byOwner: true);
        $ownerType = '\\' . ltrim($ownerMap->getType(), '\\');
        $ownerVar = '$owner';

        $lines = array_merge(
            $this->state->renderWriteIdentity($mapper, $ownerMap, $ownerVar),
            $this->renderRelationStatementCall($mapper, $step, $ownerMap, $ownerVar)
        );
        $target = $mapper->relationTarget($relation);
        if ($target !== null && $target->getIdProperties() !== []) {
            $client = $step->statement->getClient();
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
     * @param list<RelationMapIr> $relations
     * @return string[]
     */
    public function renderOwnedRelations(
        MapperIr $mapper,
        ResultMapIr $owner,
        array $relations,
        string $kind,
    ): array {
        $lines = [];
        foreach ($relations as $index => $relation) {
            $target = $mapper->relationTarget($relation)
                ?? throw new \LogicException("Missing target for owned relation '{$relation->getProperty()}'");
            $counter = $index + 1;
            $relVar = $this->state->scope->fresh('__rel' . $counter);
            $read = $this->state->renderReadExpr($mapper, $owner, '$entity', $relation->getProperty());
            $lines[] = "{$relVar} = {$read};";
            $batch = match ($kind) {
                StatementIr::KIND_INSERT => $relation->getInsertBatchId(),
                StatementIr::KIND_UPDATE => $relation->getUpdateBatchId(),
                StatementIr::KIND_DELETE => $relation->getDeleteBatchId(),
                default => throw new \LogicException("Unknown owned write '{$kind}'"),
            };
            if ($batch !== null) {
                $mask = $kind === StatementIr::KIND_UPDATE
                    ? $this->plan->operations[$owner->getId()]->relations->updateMasks[$relation->getProperty()] : null;
                array_push($lines, ...$this->renderOwnedBatch($mapper, $owner, $relation, $relVar, $batch, $counter, $mask));
                continue;
            }
            if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "if ({$relVar} !== null) {";
                array_push($lines, ...$this->renderChildWrite($mapper, $owner, $relation, $target, $kind, $relVar, '    '));
                $lines[] = '}';
                continue;
            }
            $itemVar = $this->state->scope->fresh('__item' . $counter);
            $lines[] = "if (is_iterable({$relVar})) {";
            $lines[] = "    foreach ({$relVar} as {$itemVar}) {";
            $lines[] = "        if ({$itemVar} === null) {";
            $lines[] = '            continue;';
            $lines[] = '        }';
            array_push($lines, ...$this->renderChildWrite($mapper, $owner, $relation, $target, $kind, $itemVar, '        '));
            $lines[] = '    }';
            $lines[] = '}';
        }
        return $lines;
    }

    /** @return list<string> */
    private function renderChildGuard(
        MapperIr $mapper,
        ResultMapIr $owner,
        RelationMapIr $relation,
        string $child,
        string $pad = ''
    ): array {
        $types = [];
        foreach ($mapper->relationTargets($relation) as $map) {
            $types[] = '\\' . ltrim($map->getType(), '\\') . '::class';
        }
        $invalid = count($types) === 1
            ? "{$child}::class !== {$types[0]}"
            : "!in_array({$child}::class, [" . implode(', ', $types) . '], true)';
        $lines = [];
        $branch = 'if';
        if ($relation->isLazy() && $relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
            $proxy = '\\' . $this->reads->lazy[RelationQuery::key($owner, $relation)]->proxyClass;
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
    private function renderChildWrite(
        MapperIr $mapper,
        ResultMapIr $owner,
        RelationMapIr $relation,
        ResultMapIr $target,
        string $kind,
        string $child,
        string $pad
    ): array {
        $lines = $this->renderChildGuard($mapper, $owner, $relation, $child, $pad);
        if ($target->hasDiscriminator()) {
            $lines[] = "{$pad}\$this->{$kind}Graph({$child});";
            return $lines;
        }
        $method = match ($kind) {
            StatementIr::KIND_INSERT => $this->context->methods($target)->insertGraph,
            StatementIr::KIND_UPDATE => $this->context->methods($target)->updateGraph,
            StatementIr::KIND_DELETE => $this->context->methods($target)->deleteGraph,
            default => throw new \LogicException("Unknown owned write '{$kind}'"),
        };
        $lines[] = "{$pad}\$this->{$method}({$child});";
        return $lines;
    }

    /**
     * @param RelationMapIr[] $relations
     * @return string[]
     */
    public function renderDetachRelations(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        array $relations
    ): array
    {
        $lines = [];
        foreach ($relations as $index => $relation) {
            $counter = $index + 1;
            $batch = $relation->getDetachBatchId();
            if ($batch !== null) {
                $relVar = $this->state->scope->fresh('__rel' . $counter);
                $lines[] = $relVar . ' = ' . $this->state->renderReadExpr($mapper, $resultMap, $entityVar, $relation->getProperty()) . ';';
                array_push($lines, ...$this->renderOwnedBatch($mapper, $resultMap, $relation, $relVar, $batch, $counter));
            } elseif (isset($this->plan->operations[$resultMap->getId()]->relations->detach[$relation->getProperty()])) {
                $step = $this->plan->operations[$resultMap->getId()]->relations->detach[$relation->getProperty()];
                array_push($lines, ...$this->renderRelationStatementLoop(
                    $mapper, $resultMap, $step, $entityVar, $counter, 'detach',
                ));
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
        foreach ($this->plan->operations[$resultMap->getId()]->relations->links as $index => ['link' => $step]) {
            array_push($lines, ...$this->renderRelationStatementLoop(
                $mapper, $resultMap, $step, $entityVar, $index + 1, 'link',
            ));
        }
        return $lines;
    }

    /** @return array{list<string>, list<string>} */
    public function renderLinkUpdateRelations(MapperIr $mapper, ResultMapIr $map, string $owner): array
    {
        $prepare = $writes = [];
        foreach ($this->plan->operations[$map->getId()]->relations->linkUpdates as $step) {
            $operation = $step->operation;
            $input = $this->state->scope->local('__links' . $step->position);
            if ($step->action === LinkAction::ReadAndValidate) {
                $target = $operation->target ?? throw new \LogicException('Missing link target');
                $read = $this->state->renderReadExpr($mapper, $map, $owner, $operation->relation->getProperty());
                array_push($prepare, ...$this->renderReplacementInput($mapper, $map, $operation->relation, $target, $read, $input));
            } elseif ($step->action === LinkAction::UnlinkByOwner) {
                array_push($writes, ...$this->renderRelationStatementCall($mapper, $operation, $map, $owner));
                array_push($writes, ...$this->state->renderWriteKeyCheck($mapper, $map));
            } else {
                array_push($writes, ...$this->renderRelationStatementLoop(
                    $mapper, $map, $operation, $owner, $step->position, 'link', $step->prepared ? $input : null,
                ));
            }
        }
        return [$prepare, $writes];
    }

    /** @return list<string> */
    private function renderReplacementInput(
        MapperIr $mapper,
        ResultMapIr $owner,
        RelationMapIr $relation,
        ResultMapIr $target,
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
        foreach ($this->renderRelationTarget($mapper, $owner, $relation, $target, '$__child') as $line) {
            $lines[] = '    ' . $line;
        }
        $keyed = $target->getIdProperties() !== [];
        $lines[] = "    {$input}[] = " . ($keyed ? '[$__child, $__childKey];' : '$__child;');
        $lines[] = '}';
        if ($collection && $keyed) {
            // A generator can mutate an earlier object while advancing to the next item.
            $lines[] = "foreach ({$input} as [\$__child, \$__childKey]) {";
            foreach ($this->renderRelationKeyCheck($mapper, $target, '$__child') as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = '}';
        }
        return $lines;
    }

    private function relationKeyExpr(MapperIr $mapper, ResultMapIr $map, string $child): string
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
        MapperIr $mapper,
        ResultMapIr $owner,
        RelationMapIr $relation,
        ResultMapIr $target,
        string $child
    ): array {
        $lines = $this->renderChildGuard($mapper, $owner, $relation, $child);
        $property = $relation->getProperty();
        if ($target->getIdProperties() !== []) {
            $identity = $this->context->identityTypeLiteral($target);
            $lines[] = '$__childKey = ' . $this->relationKeyExpr($mapper, $target, $child) . ';';
            $lines[] = 'if ($__childKey === null) {';
            $lines[] = "    throw new \\UnexpectedValueException('Missing relation target identifier for {$property}');";
            $lines[] = '}';
            $lines[] = "\$this->identityStore->managedForWrite({$identity}, \$__childKey, {$child});";
        }
        return $lines;
    }

    /** @return list<string> */
    private function renderRelationKeyCheck(MapperIr $mapper, ResultMapIr $target, string $child): array
    {
        $key = $this->relationKeyExpr($mapper, $target, $child);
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
        foreach ($this->plan->operations[$resultMap->getId()]->relations->links as ['unlinkByOwner' => $byOwner, 'unlink' => $unlink]) {
            if ($byOwner !== null) {
                array_push($lines, ...$this->renderRelationStatementCall($mapper, $byOwner, $resultMap, $entityVar));
            } elseif ($unlink !== null) {
                array_push($lines, ...$this->renderRelationStatementLoop(
                    $mapper, $resultMap, $unlink, $entityVar, ++$counter, 'unlink',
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
        string $label,
        ?string $input = null
    ): array {
        $relation = $step->relation;
        $target = $step->target;
        $detach = $label === 'detach' && $target !== null && $target->getIdProperties() !== [];
        $client = $step->statement->getClient();
        if (!$step->needsChild) {
            $lines = $this->renderRelationStatementCall($mapper, $step, $ownerMap, $ownerVar);
            if ($detach) {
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
                $call = $this->renderRelationKeyCheck($mapper, $target, $childVar);
            }
            $lines[] = "foreach ({$input} as {$item}) {";
        } else {
            $call = $this->renderRelationTarget($mapper, $ownerMap, $relation, $target, $childVar);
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
        if ($detach) {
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
            $map = $child ? $step->target : $owner;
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
        $parameters = $this->context->parameters[$step->statement->getId()];
        [$perCall, $args] = $parameters->graphArguments($this->state->scope, $variables, $expressions);
        return [$setup, $perCall, $args];
    }
}
