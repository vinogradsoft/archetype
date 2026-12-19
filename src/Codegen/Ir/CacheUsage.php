<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

/** @internal Shared L2 mapping values for both entities and collections. */
trait CacheUsage
{
    public const string CACHE_USAGE_READ_ONLY = 'read_only';
    public const string CACHE_USAGE_NONSTRICT_READ_WRITE = 'nonstrict_read_write';
    public const string CACHE_USAGE_READ_WRITE = 'read_write';
}
