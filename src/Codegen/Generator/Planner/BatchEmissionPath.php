<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

enum BatchEmissionPath: string
{
    /** Non-update: use current key. Single key set. */
    case SINGLE_CURRENT = 'single_current';

    /** Non-update: use lookup key (current unavailable). Single key set. */
    case SINGLE_LOOKUP = 'single_lookup';

    /** Update: both current + lookup key sets for dual eviction. */
    case UPDATE_DUAL = 'update_dual';

    /** Update: key proven stable, current-only sufficient. */
    case UPDATE_STABLE_CURRENT = 'update_stable_current';

    /** Update: key proven stable, lookup-only sufficient. */
    case UPDATE_STABLE_LOOKUP = 'update_stable_lookup';
}
