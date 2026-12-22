<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/**
 * @internal A direct call and a graph can offer different inputs. Both must
 * recover the entire previous tuple from one source before capturing a move.
 * @phpstan-import-type KeyConfig from CollectionCacheMutationPlanner
 */
final readonly class CrudEvictionPlan
{
    public CrudEmissionPath $path;
    public ?LookupOldKeyPlan $lookup;
    /** @var list<string> Components retained from the previous key during a move. */
    public array $unchanged;
    /** @var array<string, list<string>> Mask entries per component. */
    public array $maskFields;
    /** @var list<string> Changes requiring a complete snapshot in the absence of a fallback. */
    public array $guardFields;

    /**
     * @param string[] $order
     * @param array<string,string> $columns
     * @param array<string, list<string>>|null $snapshotFields
     * @param array<string, list<string>> $writes
     */
    private function __construct(
        string $kind,
        public string $relationId,
        public ResultMapIr $map,
        public CrudSide $side,
        public array $order,
        public array $columns,
        public ?StatementKeyPlan $current,
        public ?StatementKeyPlan $identity,
        public ?array $snapshotFields,
        public ?StatementKeyPlan $recovery,
        public CurrentKeyMode $currentKeyMode,
        array $writes,
    ) {
        $this->lookup = $recovery?->lookup;
        $this->maskFields = array_filter($writes);
        $this->unchanged = $writes === [] ? [] : array_values(array_diff($order, array_keys($writes)));
        $this->guardFields = $recovery === null && $this->maskFields !== []
            ? array_values(array_unique(array_merge(...array_values($this->maskFields)))) : [];
        $this->path = CrudEmissionPath::describe($kind, $current, $snapshotFields !== null, $recovery);
    }

    /**
     * @param KeyConfig $config
     * @param array<string, list<string>>|null $snapshotFields
     * @param array<string, list<string>> $writes Changed components, each with an optional list of guards.
     */
    public static function resolve(
        string $kind,
        ResultMapIr $map,
        CrudSide $side,
        array $config,
        ?StatementKeyPlan $current,
        ?array $snapshotFields,
        ?StatementKeyPlan $where,
        ?StatementKeyPlan $lookup,
        array $writes,
        ?StatementKeyPlan $identity = null,
    ): ?self {
        // Only a target delete without a current key prefers a lookup over WHERE.
        $delete = $kind === StatementIr::KIND_DELETE;
        $recovery = $delete && $current === null && $side === CrudSide::TARGET
            ? $lookup ?? $where
            : $where ?? $lookup;
        if ($current === null) {
            if (!$delete || $recovery === null) {
                return null;
            }
            if ($recovery->lookup === null) {
                $snapshotFields = null;
            }
        }
        $mode = match (true) {
            $writes === [] => CurrentKeyMode::STABLE,
            in_array([], $writes, true) => CurrentKeyMode::REQUIRES_RECOVERY,
            default => CurrentKeyMode::GUARDED,
        };
        if ($mode === CurrentKeyMode::REQUIRES_RECOVERY && $recovery === null) {
            return null;
        }

        if ($current !== null && $recovery !== null && $writes !== [] && count($writes) < count($config['paramOrder'])) {
            // The previous key is guaranteed. Do not read unsent components from PHP.
            $current = new StatementKeyPlan(array_values(array_filter(
                $current->paramSources, static fn(array $source): bool => isset($writes[$source['paramName']]),
            )));
        }

        return new self(
            $kind, $config['relationId'], $map, $side, $config['paramOrder'], $config['paramColumns'],
            $current, $identity, $snapshotFields, $recovery, $mode, $writes,
        );
    }

    public function removesChangedSnapshot(): bool
    {
        return $this->snapshotFields !== null && $this->currentKeyMode !== CurrentKeyMode::STABLE;
    }
}
