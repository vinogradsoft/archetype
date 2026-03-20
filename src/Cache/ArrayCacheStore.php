<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class ArrayCacheStore
{
    /** @var array<string, array{expiresAt:float, value:mixed}> */
    public array $values = [];

    /** @var array<string, string> */
    public array $versions = [];

    /** @var array<string, array{expiresAt:float, value:string}> */
    public array $locks = [];
}
