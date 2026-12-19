<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal Immediate snapshot effect after a successful write. */
enum SnapshotAction
{
    case NONE;
    case REPLACE;
    case MERGE;
    case REMOVE;
    case REMOVE_IF_KEY_CHANGED;
}
