<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

enum WriteGraphEmissionPath: string
{
    /** No snapshot available — single key eviction with optional guard. */
    case NO_SNAPSHOT_EVICT_CURRENT = 'no_snapshot_evict_current';

    /** No snapshot, DELETE, target side, lookup available — dual key from lookup. */
    case NO_SNAPSHOT_DELETE_LOOKUP_DUAL = 'no_snapshot_delete_lookup_dual';

    /** Snapshot available, miss fallback: WHERE-based old key dual eviction. */
    case SNAPSHOT_MISS_WHERE_DUAL = 'snapshot_miss_where_dual';

    /** Snapshot available, miss fallback: lookup-based old key dual eviction. */
    case SNAPSHOT_MISS_LOOKUP_DUAL = 'snapshot_miss_lookup_dual';

    /** Snapshot available, miss fallback: guarded current key eviction. */
    case SNAPSHOT_MISS_GUARDED = 'snapshot_miss_guarded';

    /** Cannot resolve — codegen error. */
    case FAIL = 'fail';
}
