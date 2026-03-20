<?php
declare(strict_types=1);

namespace {{namespace}};

final class {{class}}{{implements}}
{
    /** @var array<string, object> */
    private array $identityMap = [];
    private ?\Archetype\Mapper\SharedIdentityMap $identityStore = null;
    /** @var array<string, array> */
    private array $snapshots = [];
    private ?\Archetype\Mapper\SharedSnapshotMap $snapshotStore = null;{{mapperL2Properties}}

    public function __construct(
        private readonly {{dataAccessShort}} $dataAccess,
        private readonly {{objectConstructorShort}} $objectConstructor{{mapperCtorL2Args}}
    ) {}

    public function setIdentityMap(\Archetype\Mapper\SharedIdentityMap $identityMap): void
    {
        $this->identityStore = $identityMap;
    }

    public function setSnapshotMap(\Archetype\Mapper\SharedSnapshotMap $snapshotMap): void
    {
        $this->snapshotStore = $snapshotMap;
    }

    private function identityGet(string $type, ?string $key): ?object
    {
        if ($this->identityStore !== null) {
            return $this->identityStore->get($type, $key);
        }
        if ($key === null) {
            return null;
        }
        $id = $type . ':' . $key;
        return $this->identityMap[$id] ?? null;
    }

    private function identityPut(string $type, ?string $key, object $entity): void
    {
        if ($this->identityStore !== null) {
            $this->identityStore->put($type, $key, $entity);
            return;
        }
        if ($key === null) {
            return;
        }
        $id = $type . ':' . $key;
        $this->identityMap[$id] = $entity;
    }

    private function identityRemove(string $type, ?string $key): void
    {
        if ($this->identityStore !== null) {
            $this->identityStore->remove($type, $key);
            $this->snapshotRemove($type, $key);
            return;
        }
        if ($key === null) {
            return;
        }
        $id = $type . ':' . $key;
        unset($this->identityMap[$id]);
        $this->snapshotRemove($type, $key);
    }

    private function snapshotPut(string $type, ?string $key, array $snapshot): void
    {
        if ($this->snapshotStore !== null) {
            $this->snapshotStore->put($type, $key, $snapshot);
            return;
        }
        if ($key === null) {
            return;
        }
        $id = $type . ':' . $key;
        $this->snapshots[$id] = $snapshot;
    }

    private function snapshotGet(string $type, ?string $key): ?array
    {
        if ($this->snapshotStore !== null) {
            return $this->snapshotStore->get($type, $key);
        }
        if ($key === null) {
            return null;
        }
        $id = $type . ':' . $key;
        return $this->snapshots[$id] ?? null;
    }

    private function snapshotRemove(string $type, ?string $key): void
    {
        if ($this->snapshotStore !== null) {
            $this->snapshotStore->remove($type, $key);
            return;
        }
        if ($key === null) {
            return;
        }
        $id = $type . ':' . $key;
        unset($this->snapshots[$id]);
    }{{l2Support}}

{{body}}
}
