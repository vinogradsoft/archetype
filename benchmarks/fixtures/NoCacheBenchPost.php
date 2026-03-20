<?php
declare(strict_types=1);

namespace Archetype\Bench\NoCacheCollection;

final class NoCacheBenchPost
{
    public int $id;
    public string $title;

    /** @var list<NoCacheBenchComment> */
    public array $comments = [];
}
