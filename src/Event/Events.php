<?php
declare(strict_types=1);

namespace Archetype\Event;

final class Events
{
    public const PRE_FLUSH = 'preFlush';
    public const ON_FLUSH = 'onFlush';
    public const POST_FLUSH = 'postFlush';

    public const PRE_INSERT = 'preInsert';
    public const POST_INSERT = 'postInsert';

    public const PRE_UPDATE = 'preUpdate';
    public const POST_UPDATE = 'postUpdate';

    public const PRE_REMOVE = 'preRemove';
    public const POST_REMOVE = 'postRemove';

    private function __construct()
    {
    }
}
