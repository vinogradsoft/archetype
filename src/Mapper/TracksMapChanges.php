<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;
use Archetype\Database\TransactionScope;

/**
 * @internal
 * @template T
 */
trait TracksMapChanges
{
    /** @var array<string, T> */
    private array $map = [];
    private int $generation = 0;
    private ?TransactionScope $writeScope = null;
    /** @var (\Closure(string, T|null, int):void)|null */
    private ?\Closure $restoreEntry = null;

    /** @internal */
    public function isEmpty(): bool
    {
        return $this->map === [];
    }

    public function clear(): void
    {
        $this->map = [];
        ++$this->generation;
    }

    /**
     * Include changes made by generated graph writes, even for database-assigned IDs.
     *
     * @internal
     * @param callable(TransactionScope):void $write
     */
    public function trackWrites(TransactionScope $scope, callable $write): void
    {
        $previous = $this->writeScope;
        $this->writeScope = $scope;
        try {
            $write($scope);
        } finally {
            $this->writeScope = $previous;
        }
    }

    /** @param \Closure(self):void $action Run immediately on failure or when the refresh rolls back. */
    private function discardWhen(?TransactionExecutor $onRollback, \Closure $action): void
    {
        if ($onRollback === null) {
            $action($this);
            return;
        }
        if (!$onRollback instanceof TransactionHookExecutor || $onRollback->getLevel() === 0) {
            return;
        }
        $owner = \WeakReference::create($this);
        $generation = $this->generation;
        $onRollback->addAfterRollbackCallback(static function () use ($owner, $generation, $action): void {
            $store = $owner->get();
            if ($store !== null && $store->generation === $generation) {
                $action($store);
            }
        });
    }

    private function recordChange(string $id, ?TransactionExecutor $transaction = null): void
    {
        if ($this->writeScope !== null) {
            // A graph mapper can reach application code before publishing its result.
            $this->writeScope->assertCurrent(allowNested: true);
            // The connection can have its own savepoint inside a coordinated write.
            $transaction ??= $this->writeScope->executor;
        }
        if (!$transaction instanceof TransactionHookExecutor || ($transaction !== $this->writeScope?->executor && $transaction->getLevel() === 0)) {
            return;
        }
        // One restorer per map. It cannot keep a discarded session alive.
        $restore = $this->restoreEntry;
        if ($restore === null) {
            $owner = \WeakReference::create($this);
            $restore = $this->restoreEntry = static function (string $key, mixed $previous, int $generation) use ($owner): void {
                $store = $owner->get();
                if ($store !== null && $store->generation === $generation) {
                    $store->replace($key, $previous);
                }
            };
        }
        $previous = $this->map[$id] ?? null;
        $transaction->addAfterRollbackCallback(new RestoreMapEntry($restore, $id, $previous, $this->generation));
    }

    public function remove(string $type, ?string $key, ?TransactionExecutor $transaction = null): void
    {
        if ($key === null) {
            return;
        }
        $id = $type . ':' . $key;
        // The key may be reloaded between a write and its rollback, even if initially absent.
        $this->recordChange($id, $transaction);
        $this->replace($id, null);
    }

    /** @internal Direct SQL can change several unknown keys of the same type. */
    public function removeType(string $type, ?TransactionExecutor $transaction = null): void
    {
        $prefix = $type . ':';
        foreach ($this->map as $id => $_) {
            if (str_starts_with($id, $prefix)) {
                $this->recordChange($id, $transaction);
                $this->replace($id, null);
            }
        }
    }
}
