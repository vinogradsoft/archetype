<?php
declare(strict_types=1);

namespace Archetype\Cache;

/** Revisions for the query regions of one cache namespace. */
interface QueryRevisions
{
    /** Return an opaque revision, or null to bypass both cache lookup and publication. */
    public function current(string $region): ?string;

    /**
     * Reserve invalidation before SQL. Shared stores must make this visible to
     * other readers even if the cache backend and the writer both disappear.
     *
     * @return \Closure(bool):void Complete once with true on commit or false on confirmed rollback.
     */
    public function beginInvalidation(string $region): \Closure;
}
