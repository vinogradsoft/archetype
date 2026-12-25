<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\L2CacheLogger;
use Archetype\Cache\QueryResultCache;
use Archetype\Cache\QueryRevisions;
use Archetype\Database\Client;
use Archetype\Database\NoopTransactionExecutor;
use PHPUnit\Framework\TestCase;

/** @group security */
final class QueryResultCacheTest extends TestCase
{
    public function testSqlAndBindingsCannotTradeBytesAcrossANul(): void
    {
        $sql = 'SELECT :v';
        $a = ['v' => "A\0" . 'a:1:{s:1:"v";s:1:"B'];
        $longerSql = $sql . "\0" . 'a:1:{s:1:"v";s:21:"A';
        $b = ['v' => 'B'];
        // The old input was identical even before hashing.
        self::assertSame($sql . "\0" . serialize($a), $longerSql . "\0" . serialize($b));

        $this->assertSeparateReads(['db', 'rows', $sql, $a], ['db', 'rows', $longerSql, $b]);
    }

    public static function distinctQueries(): iterable
    {
        $base = ['db', 'rows', 'SELECT :v', ['v' => 0]];
        yield 'client' => [$base, ['other', 'rows', 'SELECT :v', ['v' => 0]]];
        yield 'region' => [$base, ['db', 'other', 'SELECT :v', ['v' => 0]]];
        yield 'SQL' => [$base, ['db', 'rows', "SELECT :v\0", ['v' => 0]]];
        yield 'client and SQL with embedded region' => [
            ["db\0rows\0extra", 'rows', 'SELECT :v', null],
            ['db', 'rows', "extra\0rows\0SELECT :v", null],
        ];
        yield 'region and SQL with the same old boundary' => [
            ['db', "rows\0extra", 'SELECT :v', null],
            ['db', 'rows', "extra\0SELECT :v", null],
        ];
        yield 'no bindings and empty bindings' => [
            ['db', 'rows', 'SELECT 1', null], ['db', 'rows', 'SELECT 1', []],
        ];
        foreach ([
            'string' => ['v' => '0'], 'float' => ['v' => 0.0], 'boolean' => ['v' => false],
            'null' => ['v' => null], 'name' => ['w' => 0], 'position' => [0],
            'explicit type' => ['v' => [0, 'int']],
        ] as $name => $bind) {
            yield $name => [$base, ['db', 'rows', 'SELECT :v', $bind]];
        }
        yield 'binary values' => [
            ['db', 'rows', 'SELECT :v', ['v' => "\xff\0a"]],
            ['db', 'rows', 'SELECT :v', ['v' => "\xff\0b"]],
        ];
        yield 'binary names' => [
            ['db', 'rows', 'SELECT :v', ["v\0a" => 1]],
            ['db', 'rows', 'SELECT :v', ["v\0b" => 1]],
        ];
        yield 'different explicit types' => [
            ['db', 'rows', 'SELECT :v', ['v' => ['1', \PDO::PARAM_STR]]],
            ['db', 'rows', 'SELECT :v', ['v' => ['1', \PDO::PARAM_INT]]],
        ];
        yield 'ordered parameters' => [
            ['db', 'rows', 'SELECT ?, ?', [1, 2]],
            ['db', 'rows', 'SELECT ?, ?', [2, 1]],
        ];
        yield 'nested values at the cache depth limit' => [
            ['db', 'rows', 'SELECT :v', ['v' => [['item' => 0]]]],
            ['db', 'rows', 'SELECT :v', ['v' => [['item' => 1]]]],
        ];
        yield 'float and bytes of the float' => [
            ['db', 'rows', 'SELECT :v', ['v' => 1.5]],
            ['db', 'rows', 'SELECT :v', ['v' => pack('E', 1.5)]],
        ];
    }

    /** @dataProvider distinctQueries */
    public function testEveryComponentParticipatesInTheKey(array $first, array $second): void
    {
        $this->assertSeparateReads($first, $second);
    }

    public function testEachFloatKeepsItsPrecisionIncludingInsideTypedPairs(): void
    {
        $precision = ini_get('serialize_precision');
        try {
            ini_set('serialize_precision', '2');
            $query = static fn(float $a, float $b) => [
                'db', 'rows', 'SELECT :a, :b', ['a' => $a, 'b' => [$b, \PDO::PARAM_STR]],
            ];
            $this->assertSeparateReads($query(1.21, 1.21), $query(1.22, 1.21));
            $this->assertSeparateReads($query(1.21, 1.21), $query(1.21, 1.22));
        } finally {
            ini_set('serialize_precision', (string)$precision);
        }
    }

    public function testEmptyResultHitsAndEventsExposeOnlyAVersionedDigest(): void
    {
        $events = [];
        $cache = $this->recordingCache($events);
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('db'));
        $client->expects(self::once())->method('select')->with("SELECT :v\0", ['v' => "\xff"])->willReturn([]);

        $read = static fn() => $cache->select($client, 'db', "SELECT :v\0", ['v' => "\xff"], 'rows', true, 60);
        self::assertSame([], $read());
        self::assertSame([], $read());
        self::assertSame(['miss', 'put', 'hit'], array_column($events, 0));
        $key = $events[0][2];
        self::assertMatchesRegularExpression('/\Aq2:[0-9a-f]{32}\z/', $key);
        self::assertSame([$key, $key, $key], array_column($events, 2));
    }

    public function testUncacheableRefreshEvictsOnlyTheMatchingEntry(): void
    {
        $events = [];
        $cache = $this->recordingCache($events);
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('db'));
        $refresh = [['v' => 1.5], ['v' => new \stdClass()]];
        $client->expects(self::exactly(4))->method('select')->willReturnOnConsecutiveCalls(
            [['v' => 'old']], [['v' => 'other']], $refresh, [['v' => 'new']],
        );
        $read = static fn(int|string $v, bool $lookup = true) =>
            $cache->select($client, 'db', 'SELECT :v', ['v' => $v], 'rows', $lookup, 60);
        self::assertSame([['v' => 'old']], $read(1));
        self::assertSame([['v' => 'other']], $read('1'));
        self::assertSame($refresh, $read(1, false));
        self::assertSame([['v' => 'other']], $read('1'));
        self::assertSame([['v' => 'new']], $read(1));
        self::assertSame([['v' => 'new']], $read(1));
        self::assertSame(['miss', 'put', 'miss', 'put', 'hit', 'miss', 'put', 'hit'], array_column($events, 0));
    }

    public function testUncacheableBindingsBypassRevisionsAndSerialization(): void
    {
        $checks = 0;
        $revisions = $this->createStub(QueryRevisions::class);
        $revisions->method('current')->willReturnCallback(static function () use (&$checks): ?string {
            ++$checks;
            return null;
        });
        $factory = $this->createMock(L2CacheFactory::class);
        $factory->expects(self::never())->method('getQueryRegion');
        $factory->method('getQueryRevisions')->willReturn($revisions);
        $cache = new QueryResultCache(['rows'], $factory, null);
        $object = new class {
            public function __serialize(): array
            {
                throw new \LogicException('Bindings must be checked before serialization');
            }
        };
        $recursive = [];
        $recursive[] = &$recursive;
        $client = $this->createStub(Client::class);
        $client->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('db'));
        $calls = 0;
        $client->method('select')->willReturnCallback(static function () use (&$calls): array {
            return [['call' => ++$calls]];
        });
        $tooDeep = [[[1]]];
        foreach ([$tooDeep, $object, [$object, 'string'], $recursive] as $value) {
            $bind = ['id' => 1, 'ratio' => 0.5, 'empty' => null, 'v' => $value];
            $read = static fn() => $cache->select($client, 'db', 'SELECT :id, :ratio, :empty, :v', $bind, 'rows', true, 60);
            $before = $calls;
            self::assertSame([['call' => $before + 1]], $read());
            self::assertSame([['call' => $before + 2]], $read());
            self::assertSame(0, $checks);
        }
    }

    private function recordingCache(array &$events): QueryResultCache
    {
        $logger = $this->createStub(L2CacheLogger::class);
        foreach (['miss', 'put', 'hit'] as $action) {
            $logger->method($action)->willReturnCallback(
                static function (string $region, string $key) use (&$events, $action): void {
                    $events[] = [$action, $region, $key];
                },
            );
        }
        return new QueryResultCache(['rows', 'other'], null, $logger);
    }

    private function assertSeparateReads(array $first, array $second): void
    {
        $events = [];
        $cache = $this->recordingCache($events);
        $calls = [];
        $client = $this->createStub(Client::class);
        $client->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('db'));
        $client->method('select')->willReturnCallback(
            static function (string $sql, ?array $bind) use (&$calls): array {
                $calls[] = [$sql, $bind];
                return [['call' => count($calls)]];
            },
        );
        $read = static function (array $args) use ($client, $cache): int {
            [$name, $region, $sql, $bind] = $args;
            return $cache->select($client, $name, $sql, $bind, $region, read: true, ttl: 60)[0]['call'];
        };
        self::assertSame([1, 2, 1], [$read($first), $read($second), $read($first)]);
        self::assertSame([[$first[2], $first[3]], [$second[2], $second[3]]], $calls);
        self::assertSame(['miss', 'put', 'miss', 'put', 'hit'], array_column($events, 0));
        self::assertSame([$first[1], $first[1], $second[1], $second[1], $first[1]], array_column($events, 1));
        $a = $events[0][2];
        $b = $events[2][2];
        self::assertNotSame($a, $b);
        self::assertSame([$a, $a, $b, $b, $a], array_column($events, 2));
    }
}
