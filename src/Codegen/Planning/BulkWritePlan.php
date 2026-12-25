<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ResultMapIr;

/**
 * @internal A managed per-item command. The mapper prepares the keys, and
 * DataAccess verifies them against the bindings before dispatching any row.
 */
final readonly class BulkWritePlan
{
    /** @var array<string, list<int>> Input path to prepared columns. An ordinary binding has no key columns. */
    public array $bindings;
    /** @var array<int, array<int, int>> Relation and previous-owner lookup argument to column. */
    public array $lookupIds;
    /** @var array<int, array<int, int>> Relation and new-owner key part to column. */
    public array $owners;
    /** @var array<string, array<int, int>> Child map and identity part to column. */
    public array $graphIds;
    public bool $needsKeys;

    /** @param array<string, ResultMapIr> $targets */
    public function __construct(public string $parameter, SqlPlan $sql, DirectWritePlan $direct, array $targets)
    {
        $bindings = [];
        foreach ([$sql->primary, ...array_values($sql->alternatives)] as $variant) {
            if (!$variant->isLiteral()) {
                throw new \LogicException('A per-item write requires a static SQL plan.');
            }
            foreach ($variant->bindings as $source) {
                $bindings[$source] = [];
            }
        }

        $lookupIds = $owners = $graphIds = $columns = [];
        $slot = 0;
        foreach ($direct->relations as $index => $relation) {
            if (!$relation instanceof BatchEvictionPlan || $relation->batchParam !== $parameter) {
                continue;
            }
            foreach ($relation->lookup->source->arguments ?? [] as $part => $argument) {
                $source = $parameter . '.' . $argument['property'];
                if (isset($bindings[$source])) {
                    $lookupIds[$index][$part] = $slot;
                    $columns[$source] ??= $slot;
                    $bindings[$source][] = $slot++;
                }
            }
            foreach (array_values($relation->current->paramProperties ?? []) as $part => $property) {
                $source = $parameter . '.' . $property;
                if (isset($bindings[$source])) {
                    $owners[$index][$part] = $slot;
                    $bindings[$source][] = $slot++;
                }
            }
        }
        // A graph has already checked each child identity. Share its original
        // parts with both the old-owner lookup and the SQL binding, even if
        // this batch has no cached collection.
        foreach ($targets as $id => $target) {
            foreach ($target->getIdProperties() as $part => $property) {
                $source = $parameter . '.' . $property;
                if (!isset($bindings[$source])) {
                    continue;
                }
                if (!isset($columns[$source])) {
                    $columns[$source] = $slot;
                    $bindings[$source][] = $slot++;
                }
                $graphIds[$id][$part] = $columns[$source];
            }
        }
        $this->bindings = $bindings;
        $this->graphIds = $graphIds;
        $this->lookupIds = $lookupIds;
        $this->owners = $owners;
        $this->needsKeys = $slot !== 0;
    }
}
