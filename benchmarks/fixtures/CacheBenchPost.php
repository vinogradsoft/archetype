<?php
declare(strict_types=1);

namespace Archetype\Bench\CacheCollection;

final class CacheBenchPost
{
    public int $id;
    public string $title;

    /** @var list<CacheBenchComment> */
    public array $comments = [];
}
