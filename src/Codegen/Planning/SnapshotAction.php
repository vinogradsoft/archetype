<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Immediate state effect after a successful write. */
enum SnapshotAction
{
    case NONE;
    /** The statement owns invalidation. A bulk caller must not synthesize a snapshot. */
    case UNCONFIRMED;
    case REPLACE;
    case MERGE;
    /** Discard only the snapshot. */
    case REMOVE;
    case REMOVE_IF_KEY_CHANGED;
    /** Discard the managed instance and its snapshot for one key. */
    case EVICT;
    /** An owner-only write cannot identify the individual child keys. */
    case EVICT_TYPE;

    /** A statement may cover fewer fields than a neighbouring mapper's snapshot. */
    public static function forWrite(bool $tracksIdentity, bool $partial): self
    {
        return !$tracksIdentity ? self::NONE : ($partial ? self::MERGE : self::REPLACE);
    }
}
