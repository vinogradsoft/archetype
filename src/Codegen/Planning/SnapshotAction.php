<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Immediate state effect after a successful write. */
enum SnapshotAction
{
    case NONE;
    case REPLACE;
    case MERGE;
    /** Discard only the snapshot. */
    case REMOVE;
    case REMOVE_IF_KEY_CHANGED;
    /** Discard the managed instance and its snapshot for one key. */
    case EVICT;
    /** An owner-only write cannot identify the individual child keys. */
    case EVICT_TYPE;
}
