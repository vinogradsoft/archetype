<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Cache\L2CacheApi;
use Archetype\Cache\SessionEntityCaches;
use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;
use Archetype\Database\TransactionScope;

/** One identity map and its change-tracking snapshots for a single session. */
final class SessionContext
{
    public readonly SharedIdentityMap $identityMap;
    public readonly SharedSnapshotMap $snapshotMap;
    /** @var array<string, true> */
    private array $lookups = [];
    /** @internal No registry or dispatch on writes without entity caching. */
    public private(set) ?SessionEntityCaches $entityCaches = null;

    public function __construct()
    {
        $this->identityMap = new SharedIdentityMap();
        $this->snapshotMap = new SharedSnapshotMap();
    }

    /** @internal A lookup can reuse objects loaded by any mapper in this session. */
    public function registerLookup(string $type): void
    {
        $this->lookups[$type] = true;
    }

    /**
     * @internal A neighbouring mapper may use different column names for the same identity.
     * @param \Closure(string, string):void $evict Identity type and encoded key.
     */
    public function registerEntityCache(string $type, L2CacheApi $mapper, \Closure $evict): void
    {
        ($this->entityCaches ??= new SessionEntityCaches())->register($type, $mapper, $evict);
    }

    private static function requireHooks(TransactionExecutor $tx): void
    {
        if (!$tx instanceof TransactionHookExecutor && $tx->getLevel() > 0) {
            throw new \LogicException('Direct writes with managed state require transaction hooks.');
        }
    }

    /** @internal Check rollback support before sending any managed write to the client. */
    public function directWriteScope(string $type, ?string $key, TransactionExecutor $tx): TransactionScope
    {
        self::requireHooks($tx);
        $scope = new TransactionScope($tx);
        if ($scope->level > 0) {
            // A listener can commit before the client returns. Pin invalidation to the original scope.
            $this->entityCaches?->evictAfterCommit($type, $key, $tx);
        }
        return $scope;
    }

    /** @internal The client may report a scope change even after executing the statement. */
    public function checkUpdateScope(string $type, ?string $key, TransactionScope $scope): void
    {
        try {
            $scope->assertCurrent();
        } catch (\LogicException $error) {
            $this->discardManaged($type, $key, null);
            if ($scope->level === 0) {
                $this->entityCaches?->evictAfterCommit($type, $key, null);
            }
            throw $error;
        }
    }

    private function discardManaged(string $type, ?string $key, ?TransactionExecutor $tx): void
    {
        if ($key === null) {
            // SQL can match an unassigned ID (e.g. integer 0 against a stored string '0').
            $this->identityMap->removeType($type, $tx);
            $this->snapshotMap->removeType($type, $tx);
            return;
        }
        $this->identityMap->remove($type, $key, $tx);
        $this->snapshotMap->remove($type, $key, $tx);
    }

    /**
     * @internal Only confirm a stable identity and one affected row. A graph operation
     * must abort on multiple rows, while a direct method returns the driver's result.
     */
    public function acceptUpdate(
        string $type,
        ?string $key,
        ?object $managed,
        int $rows,
        bool $keyChanged,
        ?TransactionExecutor $tx,
        ?string $graphStatement = null,
    ): bool {
        if ($rows === 1 && $key !== null && !$keyChanged && $this->identityMap->get($type, $key) === $managed) {
            return true;
        }
        // In a transaction a direct call scheduled this before SQL in directWriteScope().
        if ($tx === null || $graphStatement !== null) {
            $this->entityCaches?->evictAfterCommit($type, $key, $tx);
        }
        if ($rows === 0 && !$keyChanged) {
            return false;
        }
        $this->discardManaged($type, $key, $tx);
        if ($keyChanged) {
            throw new \RuntimeException('Entity identifier changed during write for ' . $type);
        }
        if ($graphStatement !== null && $rows !== 1) {
            throw new \RuntimeException("Expected one row for {$graphStatement}.");
        }
        return false;
    }

    /**
     * @internal Confirm only a row whose original managed instance survived application callbacks.
     * A detached copy may write the row, but it cannot publish a snapshot for another object.
     * @param array<string, mixed> $values
     * @param array<string, true> $fields
     */
    public function completeUpdate(
        string $type,
        ?string $key,
        ?object $tracked,
        int $rows,
        TransactionScope $scope,
        bool $keyChanged,
        array $values,
        array $fields,
    ): void {
        $tx = $scope->level === 0 ? null : $scope->executor;
        if (!$this->acceptUpdate($type, $key, $tracked, $rows, $keyChanged, $tx)) {
            return;
        }
        if ($tx === null) {
            $this->entityCaches?->evictAfterCommit($type, $key, null);
        }
        if ($this->snapshotMap->get($type, $key) !== null) {
            // A graph can leave only a snapshot. Forget the affected fields in that case,
            // retaining independent evidence such as an explicitly null collection owner.
            $this->snapshotMap->put($type, $key, $tracked === null ? [] : $values, $fields, $tx);
            return;
        }
        $this->discardManaged($type, $key, $tx);
    }

    /**
     * @internal Fallback for direct SQL without a proven key. Clear again after rollback
     * in case the application reloaded rows while the transaction was open.
     * @param list<string> $types Identity types mapped by the writer.
     * @return (\Closure():void)|null
     */
    public function prepareInvalidation(array $types, TransactionExecutor $tx): ?\Closure
    {
        if ($this->lookups === []) {
            return null;
        }
        $targets = array_intersect_key($this->lookups, array_flip($types));
        if ($targets === []) {
            return null;
        }
        self::requireHooks($tx);
        $clear = function () use ($targets): void {
            foreach ($targets as $type => $_) {
                $this->discardManaged($type, null, null);
            }
        };
        return function () use ($clear, $targets, $tx): void {
            $clear();
            if ($tx instanceof TransactionHookExecutor && $tx->getLevel() > 0) {
                $tx->addAfterRollbackCallback($clear);
            }
            foreach ($targets as $type => $_) {
                $this->entityCaches?->evictAfterCommit($type, null, $tx);
            }
        };
    }

    /**
     * @internal Complete a narrower read without replacing the object or accepting pending edits as clean.
     * @param array<string, true> $properties
     * @param array<string, mixed> $row
     * @param \Closure(object, array<string, mixed>, string, array<string, true>):void $hydrate
     * @param \Closure(object):array<string, mixed> $snapshot
     */
    public function completeRead(
        string $type,
        string $key,
        object $entity,
        array $properties,
        array $row,
        string $prefix,
        \Closure $hydrate,
        \Closure $snapshot,
        ?TransactionScope $scope,
    ): void {
        $original = $this->snapshotMap->get($type, $key)
            ?? throw new \LogicException("Cannot complete a partial read of {$type} without a snapshot.");
        try {
            $hydrate($entity, $row, $prefix, $this->snapshotMap->loadedProperties($entity));
            $updated = $original + $snapshot($entity);
            $scope?->assertCurrent();
        } catch (\Throwable $error) {
            $this->identityMap->discard($type, $key, $entity);
            $this->snapshotMap->discard($type, $key);
            throw $error;
        }
        if ($scope !== null) {
            $this->identityMap->discard($type, $key, $entity, $scope->executor);
            $this->snapshotMap->discard($type, $key, $scope->executor);
        }
        $this->snapshotMap->put($type, $key, $updated);
        $this->snapshotMap->recordLoaded($entity, $properties);
    }

    // A shallow clone would create a second owner of the same maps.
    private function __clone() {}
}
