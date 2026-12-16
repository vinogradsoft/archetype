<?php
declare(strict_types=1);

namespace {{namespace}};

final class {{class}}{{implements}}
{
    private \Archetype\Mapper\SharedIdentityMap $identityStore;
    private \Archetype\Mapper\SharedSnapshotMap $snapshotStore;{{mapperL2Properties}}

    public function __construct(
        private readonly {{dataAccessShort}} $dataAccess,
        private readonly {{objectConstructorShort}} $objectConstructor{{mapperCtorL2Args}}
    ) {
        $this->identityStore = new \Archetype\Mapper\SharedIdentityMap();
        $this->snapshotStore = new \Archetype\Mapper\SharedSnapshotMap();
    }

    public function setIdentityMap(\Archetype\Mapper\SharedIdentityMap $identityMap): void
    {
        $this->identityStore = $identityMap;
    }

    public function setSnapshotMap(\Archetype\Mapper\SharedSnapshotMap $snapshotMap): void
    {
        $this->snapshotStore = $snapshotMap;
    }{{l2Support}}

{{body}}
}
