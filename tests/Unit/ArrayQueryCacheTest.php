<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\ArrayCacheStore;
use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use PHPUnit\Framework\TestCase;

/** @group security */
final class ArrayQueryCacheTest extends TestCase
{
    public function testOnlyTheReservedRegionIsHiddenAcrossFactories(): void
    {
        $config = new RegionsConfiguration();
        $store = new ArrayCacheStore();
        $writer = (new ArrayL2CacheFactory($config, ' app ', $store))->getQueryRevisions();
        $reader = (new ArrayL2CacheFactory($config, 'app', $store))->getQueryRevisions();
        $other = (new ArrayL2CacheFactory($config, 'other', $store))->getQueryRevisions();
        $separate = (new ArrayL2CacheFactory($config, 'app', new ArrayCacheStore()))->getQueryRevisions();
        $stamp = $reader->current('0');
        $neighbor = $reader->current('01');
        $isolated = $other->current('0');
        $independent = $separate->current('0');
        self::assertIsString($stamp);

        $release = $writer->beginInvalidation(' 0 ');
        self::assertNull($writer->current('0'));
        self::assertNull($reader->current(' 0 '));
        self::assertSame($neighbor, $reader->current('01'));
        self::assertSame($isolated, $other->current('0'));
        self::assertSame($independent, $separate->current('0'));
        $release(false);
        self::assertSame($stamp, $reader->current('0'));
        self::assertSame($stamp, $writer->current(' 0 '));
    }

    public function testColdRegionCannotAcquireARevisionDuringAWrite(): void
    {
        $config = new RegionsConfiguration();
        $store = new ArrayCacheStore();
        $writer = (new ArrayL2CacheFactory($config, 'app', $store))->getQueryRevisions();
        $release = $writer->beginInvalidation('users');
        $reader = (new ArrayL2CacheFactory($config, 'app', $store))->getQueryRevisions();
        self::assertNull($reader->current('users'));
        self::assertNull($writer->current(' users '));
        $release(true);
        $stamp = $reader->current('users');
        self::assertIsString($stamp);
        self::assertSame($stamp, $writer->current('users'));
    }

    public function testCompletedCallbackCannotReleaseAnotherWriteOrChangeItsOutcome(): void
    {
        $revisions = (new ArrayL2CacheFactory(new RegionsConfiguration()))->getQueryRevisions();
        $stamp = $revisions->current('users');
        $first = $revisions->beginInvalidation('users');
        $second = $revisions->beginInvalidation('users');
        $second(false);
        $second(true);
        unset($second);
        self::assertNull($revisions->current('users'));
        $first(false);
        self::assertSame($stamp, $revisions->current('users'));
    }

    public function testAbandonedWriteReleasesItsReservationEvenIfEvictionThrows(): void
    {
        $factory = new ArrayL2CacheFactory(new RegionsConfiguration());
        $revisions = $factory->getQueryRevisions();
        $stamp = $revisions->current('users');
        $other = $revisions->beginInvalidation('users');
        $abandoned = $revisions->beginInvalidation('users');
        self::assertNull($revisions->current('users'));

        // Inject an eviction failure through the region. Generated queries cache only scalar data.
        $factory->getQueryRegion('users')->put('fault', new class {
            public function __destruct()
            {
                throw new \RuntimeException('Eviction failed.');
            }
        }, 0);
        unset($abandoned);
        self::assertNull($revisions->current('users'));
        $other(false);
        $next = $revisions->current('users');
        self::assertIsString($next);
        self::assertNotSame($stamp, $next);
    }

    public static function completions(): iterable
    {
        yield 'both roll back' => [false, false];
        yield 'commit then rollback' => [true, false];
        yield 'rollback then commit' => [false, true];
        yield 'both commit' => [true, true];
    }

    /** @dataProvider completions */
    public function testEachWriteReleasesOnlyItsOwnReservation(bool $commitFirst, bool $commitSecond): void
    {
        $config = new RegionsConfiguration();
        $store = new ArrayCacheStore();
        $a = new ArrayL2CacheFactory($config, 'app', $store);
        $b = new ArrayL2CacheFactory($config, 'app', $store);
        $stamp = $a->getQueryRevisions()->current('users');
        $rows = $a->getQueryRegion('users');
        $rows->put('key', 'original', 60);
        $first = $a->getQueryRevisions()->beginInvalidation('users');
        $second = $b->getQueryRevisions()->beginInvalidation('users');

        $first($commitFirst);
        self::assertNull($a->getQueryRevisions()->current('users'));
        self::assertNull($b->getQueryRevisions()->current('users'));
        self::assertSame($commitFirst ? null : 'original', $rows->get('key'));
        $second($commitSecond);
        $next = $b->getQueryRevisions()->current('users');
        self::assertIsString($next);
        self::assertSame($next, $a->getQueryRevisions()->current('users'));
        $changed = $commitFirst || $commitSecond;
        self::assertSame($changed, $stamp !== $next);
        self::assertSame($changed ? null : 'original', $rows->get('key'));
    }
}
