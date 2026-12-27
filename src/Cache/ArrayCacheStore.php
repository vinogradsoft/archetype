<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class ArrayCacheStore
{
    private int $lastQueryRevision = 0;

    /** @var array<array-key, array<array-key, string>> */
    public array $queryRevisions = [];

    /** @var array<array-key, array<array-key, int>> Active writers by namespace and query region. */
    public array $pendingQueryInvalidations = [];

    /** @var array<string, array<array-key, array{expiresAt:float, value:mixed}>> */
    public array $values = [];

    /** @var array<string, array<array-key, array{expiresAt:float, value:string}>> */
    public array $locks = [];

    /** @internal Rows cannot outlive this store, even if individual revisions are lost. */
    public function newQueryRevision(): string
    {
        return (string) ++$this->lastQueryRevision;
    }
}
