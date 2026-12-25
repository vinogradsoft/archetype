<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/**
 * Opt a custom Iterator or IteratorAggregate into replay for a queued graph write.
 * Each instance represents one finite input. Supply a new instance to change it.
 *
 * @template TKey
 * @template TValue
 * @extends \Traversable<TKey, TValue>
 */
interface SinglePassCollection extends \Traversable {}
