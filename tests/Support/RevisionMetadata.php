<?php
declare(strict_types=1);

namespace Test\Support;

/** Loaded in a separate process. Only the mode reported by fstat differs. */
final class RevisionMetadata
{
    public static int $mode;
    public static mixed $handle;
}

namespace Archetype\Cache;

use Test\Support\RevisionMetadata;

function fstat($stream): array|false
{
    RevisionMetadata::$handle = $stream;
    $stat = \fstat($stream);
    if ($stat !== false) {
        $stat['mode'] = ($stat['mode'] & ~0777) | RevisionMetadata::$mode;
    }
    return $stat;
}
