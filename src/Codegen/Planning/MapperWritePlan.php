<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\WriteGraph;

/**
 * @internal Shared graph and operations in result map order.
 * @phpstan-type Writers non-empty-list<string>
 * @phpstan-import-type ChangeMask from \Archetype\Mapper\WriteGraphMapper
 */
final readonly class MapperWritePlan
{
    /** @var array<string, array<string, list<Writers>>> Additional checks before a cascade, by map and operation. */
    public array $preflight;
    /** @var array<string, array<string, array<string, int|string>>> Statement, map and SQL name to ID position or snapshot field. */
    public array $graphKeys;
    /** @var array<string, array<string, string>> Statement and SQL name to a converted key's input path. */
    public array $convertedKeys;
    /** @var array<string, array<string, true>> Writable properties a narrower reader may have omitted, by class. */
    public array $updateFields;
    /** @var array<string, ChangeMask> Automatic updates whose mask differs from the snapshot diff, by concrete class. */
    public array $changeMasks;
    /** @var array<string, list<string>> Concrete types reachable through each owner's update. */
    public array $ownedUpdates;

    /**
     * @param array<string, MapWritePlan> $operations Indexed by resultMap ID.
     * @param array<string, CompiledSelect|CompiledDml> $statements
     */
    public function __construct(
        public WriteGraph $graph,
        public array $operations,
        array $statements,
    ) {
        $updateFields = $changeMasks = [];
        foreach ($operations as $write) {
            if ($write->update === null) {
                continue;
            }
            $type = ltrim($write->map->getType(), '\\');
            if ($write->fields->required !== []) {
                $updateFields[$type] = ($updateFields[$type] ?? []) + $write->fields->required;
            }
            if ($write->fields->changeMask !== null) {
                $changeMasks[$type] = $write->fields->changeMask;
            }
        }
        $this->updateFields = $updateFields;
        $this->changeMasks = $changeMasks;
        $this->ownedUpdates = $this->ownedUpdateTypes();
        $preflight = $keys = $collectionWrites = [];
        foreach (['insert', 'update', 'delete'] as $kind) {
            foreach ($operations as $id => $write) {
                $operation = $write->{$kind};
                foreach ($operation->steps ?? [] as $index => $step) {
                    $statement = $statements[$step->statementId];
                    if (!$statement instanceof CompiledDml || $statement->keyInputs === []) {
                        continue;
                    }
                    $sources = self::graphKeys($write, $operation, $step, $statement, $index === 0);
                    if ($sources !== []) {
                        $keys[$statement->id][$id] = $sources;
                    }
                    if ($operation->evictions !== []) {
                        $collectionWrites[$statement->id] = true;
                    }
                }
            }
            foreach ($this->cascadeChecks($kind, $statements) as $id => $checks) {
                $preflight[$id][$kind] = $checks;
            }
        }
        $this->preflight = $preflight;
        $this->graphKeys = $keys;
        $converted = [];
        foreach ($statements as $statement) {
            if (!$statement instanceof CompiledDml || $statement->keyInputs === []) {
                continue;
            }
            // Collection writes can also prepare keys from an owner lookup or a WHERE fallback.
            $collections = !$statement->direct->isEmpty() || isset($collectionWrites[$statement->id]);
            foreach ($statement->keyInputs as $name => $input) {
                if ($input->embedded !== null || !$input->read?->field?->hasConversion()) {
                    continue;
                }
                if ($collections || array_any($keys[$statement->id] ?? [], static fn(array $map): bool => isset($map[$name]))) {
                    $converted[$statement->id][$name] = $input->path;
                }
            }
        }
        $this->convertedKeys = $converted;
    }

    /**
     * A managed grandchild can be dirty even when its intermediate owner has no pending update.
     * Batch statements stop at their targets. Per-child graph calls can cascade further.
     *
     * @return array<string, list<string>>
     */
    private function ownedUpdateTypes(): array
    {
        $result = [];
        foreach ($this->graph->relationUpdates as $root => $_) {
            $owner = ltrim($this->operations[$root]->map->getType(), '\\');
            $pending = [$root];
            $visited = $types = [];
            while ($pending !== []) {
                $id = array_pop($pending);
                if (isset($visited[$id])) {
                    continue;
                }
                $visited[$id] = true;
                $write = $this->operations[$id];
                foreach ([...$write->relations->updateBefore, ...$write->relations->updateAfter] as $step) {
                    if ($step instanceof OwnedBatchWriteStep) {
                        $types += array_fill_keys($step->target->types, true);
                        continue;
                    }
                    if (!$step instanceof OwnedChildWriteStep) {
                        continue;
                    }
                    foreach ($this->graph->targets($write->map, $step->relation) as $target) {
                        if ($this->operations[$target->getId()]->fullUpdateMethod === null) {
                            continue;
                        }
                        $types[ltrim($target->getType(), '\\')] = true;
                        $pending[] = $target->getId();
                    }
                }
            }
            unset($types[$owner]);
            if ($types !== []) {
                $result[$owner] = array_keys($types);
            }
        }
        return $result;
    }

    /** @return array<string, int|string> Only prepared values available before this statement. */
    private static function graphKeys(
        MapWritePlan $write,
        WriteOperationPlan $operation,
        GraphWriteStep $step,
        CompiledDml $statement,
        bool $first,
    ): array {
        $insert = $operation->insertState;
        $ids = $first && $insert?->generatedProperty !== null ? [] : array_flip($write->map->getIdProperties());
        $fields = [];
        if ($operation->snapshot === SnapshotAction::REPLACE && !($first && $insert?->snapshotAfter)) {
            $properties = array_flip($write->fields->properties);
            $plans = $step->viaMapper
                ? [...$statement->direct->owners, ...$statement->direct->targets] : $operation->evictions;
            foreach ($plans as $plan) {
                foreach ($plan->current->paramSources ?? [] as $source) {
                    $property = $source['property'];
                    if (isset($properties[$property])) {
                        $fields[$property] = $properties[$property];
                    }
                }
            }
        }
        $keys = [];
        foreach ($statement->keyInputs as $binding => $input) {
            if (($step->arguments[$input->root] ?? null) !== GraphArgument::ENTITY) {
                continue;
            }
            $property = $input->property();
            $source = $ids[$property] ?? $fields[$property] ?? null;
            if ($source !== null) {
                $keys[$binding] = $source;
            }
        }
        return $keys;
    }

    /**
     * A child may require a hook or a common executor for a multi-statement
     * identity. Check it before a preceding parent or sibling can change rows.
     *
     * @param 'insert'|'update'|'delete' $kind
     * @param array<string, CompiledSelect|CompiledDml> $statements
     * @return array<string, list<Writers>>
     */
    private function cascadeChecks(string $kind, array $statements): array
    {
        $parents = $checks = $roots = [];
        foreach ($this->operations as $id => $map) {
            $own = $map->{$kind};
            $before = $map->relations->{$kind . 'Before'};
            $after = $map->relations->{$kind . 'After'};
            $edges = 0;
            foreach ([...$before, ...$after] as $step) {
                if ($step instanceof CascadeGuard) {
                    continue;
                }
                if ($step instanceof LinkUpdateStep) {
                    if ($step->action === LinkAction::ReadAndValidate) {
                        continue;
                    }
                    $step = $step->operation;
                }
                ++$edges;
                if ($step instanceof OwnedChildWriteStep) {
                    foreach ($this->graph->targets($map->map, $step->relation) as $target) {
                        $parents[$target->getId()][$id] = true;
                    }
                    continue;
                }
                $statement = $statements[$step->statementId];
                if ($step->snapshot !== SnapshotAction::NONE || self::publishes($statement)) {
                    $checks[$id]['client:' . $statement->client] = [$statement->client];
                }
            }
            // A lone relation without a parent statement checks its own writer
            // when the first item actually exists.
            if ($edges > 0 && ($own !== null || $edges > 1)) {
                $roots[$id] = $kind !== 'update' || $before === [];
            }
            if ($own?->managesState()) {
                $key = $own->client === null ? 'identity:' . $id : 'client:' . $own->client;
                $checks[$id][$key] = $own->clients;
            } else {
                foreach ($own->steps ?? [] as $step) {
                    $statement = $statements[$step->statementId];
                    if (self::publishes($statement)) {
                        $checks[$id]['client:' . $statement->client] = [$statement->client];
                    }
                }
            }
        }

        // Propagate each requirement once per edge, including shared subgraphs and cycles.
        $pending = [];
        foreach ($parents as $child => $_) {
            foreach ($checks[$child] ?? [] as $key => $_writers) {
                $pending[] = [$child, $key];
            }
        }
        while ($pending !== []) {
            [$child, $key] = array_pop($pending);
            foreach ($parents[$child] as $parent => $_) {
                if (!isset($checks[$parent][$key])) {
                    $checks[$parent][$key] = $checks[$child][$key];
                    if (isset($parents[$parent])) {
                        $pending[] = [$parent, $key];
                    }
                }
            }
        }

        $result = [];
        foreach ($roots as $id => $checksOwnerFirst) {
            $own = $this->operations[$id]->{$kind};
            $required = $checks[$id] ?? [];
            if ($checksOwnerFirst && $own?->managesState()) {
                unset($required['identity:' . $id]);
                foreach ($own->clients as $client) {
                    unset($required['client:' . $client]);
                }
            }
            if ($required !== []) {
                $result[$id] = array_values($required);
            }
        }
        return $result;
    }

    private static function publishes(CompiledSelect|CompiledDml $statement): bool
    {
        return $statement instanceof CompiledDml && (!$statement->direct->isEmpty() || $statement->invalidateQueries !== null);
    }
}
