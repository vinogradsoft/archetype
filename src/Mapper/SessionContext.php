<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/** One identity map and its change-tracking snapshots for a single session. */
final readonly class SessionContext
{
    public SharedIdentityMap $identityMap;
    public SharedSnapshotMap $snapshotMap;

    public function __construct()
    {
        $this->identityMap = new SharedIdentityMap();
        $this->snapshotMap = new SharedSnapshotMap();
    }

    // A shallow clone would create a second owner of the same maps.
    private function __clone() {}
}
