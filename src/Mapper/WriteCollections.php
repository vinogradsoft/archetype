<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/**
 * Collection membership for one graph call or flush, including its transaction retries.
 * @phpstan-type Cursors \WeakMap<\Traversable<mixed, mixed>, list<mixed>|false>
 * @phpstan-type Replay \WeakMap<WriteContext, Cursors>
 */
final class WriteCollections
{
    /** @var \WeakMap<object, array<string, list<mixed>|false>>|null */
    private ?\WeakMap $relations = null;

    /** @param Replay|null $replay Only the queue can retain consumed cursors across calls. */
    public function __construct(private ?\WeakMap $replay = null) {}

    /** @return list<mixed>|false|null Null means the property has not been read yet. */
    public function get(object $owner, string $relation): array|false|null
    {
        return $this->relations[$owner][$relation] ?? null;
    }

    /**
     * Key by owner and relation, even for arrays and getters returning a new container.
     * A missing collection must still fail a link replacement, unlike an explicit [].
     * @return list<mixed>|false
     */
    public function capture(WriteContext $write, object $owner, string $relation, mixed $source): array|false
    {
        $items = $this->read($write, $source, snapshot: true);
        $this->relations ??= new \WeakMap();
        $this->relations[$owner] ??= [];
        return $this->relations[$owner][$relation] = $items;
    }

    /**
     * A collection read only by DML can stream unless it needs replay on rollback.
     * @return ($snapshot is true ? list<mixed>|false : iterable<mixed, mixed>|false)
     */
    public function read(WriteContext $write, mixed $source, bool $snapshot = false): iterable|false
    {
        if ($source instanceof \Traversable) {
            // A factory may supply a fresh iterator or the same consumed cursor.
            $path = [];
            while ($source instanceof \IteratorAggregate && !$source instanceof SinglePassCollection) {
                self::enter($source, $path);
                $source = $source->getIterator();
            }
            if (isset($this->replay[$write][$source]) || self::requiresReplay($source, $path)) {
                return $this->consumeOnce($write, $source);
            }
        } elseif (!is_array($source)) {
            return false;
        }
        return $snapshot ? self::members($source) : $source;
    }

    /**
     * Inspect the iterator graph without consuming it. Only the outer sequence
     * can be replayed correctly, including its filters and ordering.
     * @param \Traversable<mixed, mixed> $cursor
     * @param array<int, \Traversable<mixed, mixed>> $path Ancestors, never siblings.
     */
    private static function requiresReplay(\Traversable $cursor, array &$path): bool
    {
        $replay = $cursor instanceof \Generator
            || $cursor instanceof \NoRewindIterator
            || $cursor instanceof SinglePassCollection;
        if (!$cursor instanceof \OuterIterator) {
            return $replay;
        }

        $id = self::enter($cursor, $path);
        // AppendIterator exposes only the active part via getInnerIterator().
        // Clone the list iterator so inspection cannot advance the original.
        $parts = $cursor instanceof \AppendIterator
            ? clone $cursor->getArrayIterator()
            : [$cursor->getInnerIterator()];
        foreach ($parts as $part) {
            // Keep checking for cycles after finding a single-pass part.
            if ($part !== null && self::requiresReplay($part, $path)) {
                $replay = true;
            }
        }
        unset($path[$id]);
        return $replay;
    }

    /**
     * @param \Traversable<mixed, mixed> $cursor
     * @param array<int, \Traversable<mixed, mixed>> $path
     */
    private static function enter(\Traversable $cursor, array &$path): int
    {
        $id = spl_object_id($cursor);
        if (isset($path[$id])) {
            throw new \LogicException('Circular collection iterator.');
        }
        $path[$id] = $cursor;
        return $id;
    }

    /**
     * @param \Traversable<mixed, mixed> $source
     * @return list<mixed>
     */
    private function consumeOnce(WriteContext $write, \Traversable $source): array
    {
        $this->replay ??= new \WeakMap();
        $cursors = $this->replay[$write] ?? null;
        if ($cursors === null) {
            /** @var Cursors $cursors */
            $cursors = new \WeakMap();
            $this->replay[$write] = $cursors;
        }
        $items = $cursors[$source] ?? null;
        if ($items === false) {
            throw new \LogicException('Replace the incomplete single-pass collection before retrying.');
        }
        if ($items !== null) {
            return $items;
        }
        // A failing cursor may otherwise resume in the middle or appear empty on retry.
        $cursors[$source] = false;
        return $cursors[$source] = self::members($source);
    }

    /**
     * Copy values, not reference slots. Both an array copy and iterator_to_array can retain & aliases.
     * @param iterable<mixed, mixed> $source
     * @return list<mixed>
     */
    private static function members(iterable $source): array
    {
        $items = [];
        foreach ($source as $item) {
            $items[] = $item;
        }
        return $items;
    }
}
