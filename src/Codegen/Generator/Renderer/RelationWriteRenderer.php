<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Planning\CascadeGuard;
use Archetype\Codegen\Planning\GraphArgument;
use Archetype\Codegen\Planning\LinkAction;
use Archetype\Codegen\Planning\LinkUpdateStep;
use Archetype\Codegen\Planning\MapWritePlan;
use Archetype\Codegen\Planning\OwnedBatchWriteStep;
use Archetype\Codegen\Planning\OwnedChildWriteStep;
use Archetype\Codegen\Planning\RelationWritePlan;
use Archetype\Codegen\Planning\RelationWriteStep;
use Archetype\Codegen\Planning\RelationWriteTarget;
use Archetype\Codegen\Planning\SnapshotAction;

/**
 * @internal Owned children, orphan removals and link table operations in planned order.
 * @phpstan-import-type Step from RelationWritePlan
 */
final readonly class RelationWriteRenderer
{
    public function __construct(
        private GeneratorContext $context,
        private MappedStateRenderer $access,
        private WriteStateRenderer $state,
        private WritePolicyRenderer $policy,
    ) {}

    /**
     * @return list<string>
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
        OwnedBatchWriteStep $step,
        string $items,
        int $counter,
    ): array {
        $id = $step->statementId;
        $statement = $this->context->mapping->dml($id);
        $method = $step->method;
        if ($step->snapshot === SnapshotAction::NONE) {
            return $this->renderBatchChunkCall($items, '$this->' . $method, $step->chunkSize, $counter);
        }
        $target = $step->target->map;
        $client = $statement->client;
        $insert = $step->snapshot === SnapshotAction::REPLACE;
        $merge = $step->snapshot === SnapshotAction::MERGE;
        $save = $insert || $merge;
        $columns = $statement->trackedBulk->graphIds[$target->getId()] ?? [];
        $lines = [
            '$__writeChunk = function (array $__items): void {',
            '    $__prepared = [];',
            ...($columns === [] ? [] : ['    $__bulkKeys = [];']),
            '    foreach ($__items as $entity) {',
            ...$this->renderChildGuard($step->relation, $step->target, '$entity', '        '),
        ];
        $state = $this->state->forClosure('__items');
        $prepare = $state->renderWriteIdentity($target, '$entity', forUpdate: $merge);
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
        foreach ($columns as $part => $slot) {
            $lines[] = "        \$__bulkKeys[{$slot}][] = \$__keyPart{$part};";
        }
        // Repeated DELETE inputs still occupy separate SQL positions.
        $bulk = $statement->trackedBulk !== null;
        $offset = $bulk && !$step->checkDuplicateIds ? '' : '$__key';
        $value = $bulk && !$save ? '$__key' : "[{$tuple}]";
        $lines[] = "        \$__prepared[{$offset}] = {$value};";
        $lines[] = '    }';
        $executor = WriteStateRenderer::transactionExpr($client);
        $pad = '    ';
        if ($bulk) {
            $type = $this->context->identityTypeLiteral($target);
            $keys = $save ? 'array_column($__prepared, 0)' : 'array_values($__prepared)';
            $lines[] = "    \$__tx = {$executor};";
            $lines[] = "    \$__invalidate = \$this->context->prepareBatchInvalidation({$type}, {$keys}, \$__tx);";
            $lines[] = '    $__written = [];';
            $lines[] = '    try {';
            $arguments = $columns === [] ? '' : ', $__bulkKeys';
            $lines[] = "        \$this->{$method}(\$__items, \$__written{$arguments});";
            if ($save) {
                if ($target->hasCache()) {
                    $lines[] = '        $__cacheTx = \\Archetype\\Database\\TransactionScope::activeHooks($__tx);';
                }
                $lines[] = '        $__position = 0;';
            }
            $pad .= '    ';
        } else {
            foreach ($state->prepareWrite($executor, $save && $target->hasCache()) as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = "    \$this->{$method}(\$__items);";
        }
        if (!$bulk || $save) {
            $lines[] = "{$pad}foreach (\$__prepared as [{$tuple}]) {";
            if ($bulk) {
                $lines[] = '            if (!isset($__written[$__position++])) {';
                $lines[] = '                continue;';
                $lines[] = '            }';
            }
            $sync = $save
                ? array_merge(
                    $state->renderWriteKeyCheck($target),
                    $state->renderStoredIdentity(
                        $target, $client, $insert,
                        $step->mask === null ? 'null' : WriteStateRenderer::renderFieldMask($step->mask),
                    ),
                )
                : [$state->renderIdentityEviction($target)];
            foreach ($sync as $line) {
                $lines[] = $pad . '    ' . $line;
            }
            $lines[] = $pad . '}';
        }
        if ($bulk) {
            if ($save) {
                // A confirmed snapshot supersedes the failure-path invalidation.
                $lines[] = '        $__written = [];';
            }
            $lines[] = '    } finally {';
            $lines[] = '        $__invalidate($__written);';
            $lines[] = '    }';
        }
        $lines[] = '};';
        return array_merge($lines, $this->renderBatchChunkCall($items, '$__writeChunk', $step->chunkSize, $counter));
    }

    public function renderOrphanRemovalMethod(
        string $methodName,
        OwnedBatchWriteStep|OwnedChildWriteStep $step,
    ): string {
        if ($step instanceof OwnedBatchWriteStep) {
            $lines = $this->renderOwnedBatch($step, '$items', 1);
        } else {
            $lines = !$this->context->mapping->writes->graph->policies ? [] : [
                ...$this->policy->initialize(),
                '$write->assertSession($this->context);',
                '$items = $collections->read($write, $items, snapshot: true);',
                ...$this->policy->orphanChecks(),
            ];
            $lines[] = "foreach (\$items as \$item) {";
            $lines[] = "    if (\$item === null) {";
            $lines[] = "        continue;";
            $lines[] = "    }";
            array_push($lines, ...$this->renderChildWrite($step, '$item', '    '));
            $lines[] = "}";
        }

        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}(iterable \$items{$this->policy->parameter}): void
    {
{$body}
    }
PHP;
    }

    public function renderOrphanRemovalByOwnerMethod(
        ResultMapIr $ownerMap,
        string $methodName,
        RelationWriteStep $step,
    ): string {
        $ownerType = '\\' . ltrim($ownerMap->getType(), '\\');
        $ownerVar = '$owner';

        $lines = array_merge(
            $this->policy->enter($ownerMap, 'byOwner', relation: $step->relation->getProperty()),
            $this->state->renderWriteIdentity($ownerMap, $ownerVar),
            $this->renderRelationStatementLoop($ownerMap, $step, $ownerVar, 1)
        );
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$ownerType} \$owner{$this->policy->parameter}): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param list<Step> $steps
     * @return list<string>
     */
    public function renderSteps(MapWritePlan $write, array $steps, bool $partial = false): array
    {
        $owner = $write->map;
        $lines = [];
        $counter = 0;
        foreach ($steps as $step) {
            if ($step instanceof CascadeGuard) {
                $check = match ($step) {
                    CascadeGuard::RequireFullUpdateFields => $partial ? [] : [WriteStateRenderer::requireLoaded($write->fields)],
                    CascadeGuard::ReadOwnerKey => $this->state->renderWriteIdentity($owner, '$entity'),
                    CascadeGuard::CheckOwnerKey => $this->state->renderWriteKeyCheck($owner),
                };
                array_push($lines, ...$check);
                continue;
            }
            if ($step instanceof LinkUpdateStep) {
                array_push($lines, ...$this->renderLinkUpdate($owner, $step));
                continue;
            }
            ++$counter;
            if ($step instanceof RelationWriteStep) {
                array_push($lines, ...$this->renderRelationStatementLoop($owner, $step, '$entity', $counter));
                continue;
            }
            $relation = $step->relation;
            $relVar = $this->state->scope->fresh('__rel' . $counter);
            $read = $this->state->renderReadExpr($owner, '$entity', $relation->getProperty());
            $read = $this->policy->input($relation, $read);
            $lines[] = "{$relVar} = {$read};";
            if ($step instanceof OwnedBatchWriteStep) {
                array_push($lines, ...$this->renderOwnedBatch($step, $relVar, $counter));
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
        $lines[] = "{$pad}\$this->{$step->method}({$child}{$this->policy->argument});";
        return $lines;
    }

    /** @return string[] */
    private function renderLinkUpdate(ResultMapIr $map, LinkUpdateStep $step): array
    {
        $operation = $step->operation;
        $input = $this->state->scope->local('__links' . $step->position);
        if ($step->action === LinkAction::ReadAndValidate) {
            $target = $operation->target ?? throw new \LogicException('Missing link target');
            $property = $operation->relation->getProperty();
            $required = WriteStateRenderer::renderFieldMask([$property => true]);
            $read = $this->state->renderReadExpr($map, '$entity', $property);
            $read = $this->policy->input($operation->relation, $read);
            return [
                "\$this->snapshotStore->requireLoaded(\$entity, {$required});",
                ...$this->renderReplacementInput($operation->relation, $target, $read, $input),
            ];
        }
        return $this->renderRelationStatementLoop(
            $map, $operation, '$entity', $step->position, $step->prepared ? $input : null,
        );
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
            $parts[] = $this->access->renderIdentityRead($map, $child, $id);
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
    private function renderRelationStatementLoop(
        ResultMapIr $ownerMap,
        RelationWriteStep $step,
        string $ownerVar,
        int $counter,
        ?string $input = null
    ): array {
        $relation = $step->relation;
        $target = $step->target?->map;
        $client = $this->context->mapping->dml($step->statementId)->client;
        $prepare = $step->snapshot === SnapshotAction::NONE ? [] : $this->state->prepareWrite(
            WriteStateRenderer::transactionExpr($client), false, '__relationTx',
        );
        if (!$step->needsChild) {
            $lines = [...$prepare, ...$this->renderRelationStatementCall($step, $ownerMap, $ownerVar)];
            if ($step->snapshot === SnapshotAction::EVICT_TYPE) {
                $lines[] = $this->state->renderIdentityEviction($target, 'null', '$__relationTx');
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
            $step, $ownerMap, $ownerVar, $childVar, $counter,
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
            $read = $this->state->renderReadExpr($ownerMap, $ownerVar, $relation->getProperty());
            $lines[] = $relVar . ' = ' . $this->policy->input($relation, $read) . ';';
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
        if ($step->policy?->childTenant !== null) {
            $read = $this->state->renderReadExpr($target, $childVar, $step->policy->childTenant);
            $call[] = "\$write->checkTenant({$read});";
        }
        array_push($call, ...$perChild, ...$prepare);
        $call[] = "\$this->{$method}({$argsList});";
        if ($step->snapshot === SnapshotAction::EVICT) {
            $call[] = $this->state->renderIdentityEviction($target, '$__childKey', '$__relationTx');
        }
        array_push($call, ...$this->state->renderWriteKeyCheck($ownerMap));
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
        RelationWriteStep $step,
        ResultMapIr $owner,
        string $ownerVar,
    ): array {
        [, $setup, $argsList] = $this->renderRelationArguments($step, $owner, $ownerVar);
        return [...$setup, "\$this->{$step->method}({$argsList});"];
    }

    /** @return array{list<string>,list<string>,string} Before the loop, before each call, and the arguments. */
    private function renderRelationArguments(
        RelationWriteStep $step,
        ResultMapIr $owner,
        string $ownerVar,
        ?string $childVar = null,
        int $counter = 0,
    ): array {
        $setup = $variables = $expressions = [];
        foreach ($step->arguments as $name => $argument) {
            if ($argument instanceof GraphArgument) {
                $expressions[$name] = WritePolicyRenderer::value($argument);
                continue;
            }
            ['child' => $child, 'property' => $property] = $argument;
            $map = $child ? $step->target->map : $owner;
            $object = $child ? $childVar : $ownerVar;
            $value = $property === null ? $object : $this->state->renderReadExpr($map, $object, $property);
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
