<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use PDO;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

final class PdoClientStatementCacheStatsTest extends TestCase
{
    public static function scalarBindings(): iterable
    {
        yield 'false' => [false, 0, 'integer'];
        yield 'true' => [true, 1, 'integer'];
        yield 'integer' => [7, 7, 'integer'];
        yield 'zero' => [0, 0, 'integer'];
        yield 'zero text' => ['0', '0', 'text'];
        yield 'empty text' => ['', '', 'text'];
        yield 'text' => ['07', '07', 'text'];
        yield 'null' => [null, null, 'null'];
    }

    public static function invalidLayouts(): iterable
    {
        yield 'sparse' => [[1 => 0]];
        yield 'mixed' => [['v' => '0', 1 => false]];
        yield 'unnamed' => [['' => null]];
    }

    /**
     * @requires extension pdo_sqlite
     * @dataProvider invalidLayouts
     */
    public function testOnlyListsCanUsePositionalSlots(array $values): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Named parameter key');
        $client->select('SELECT :v', $values);
    }

    /**
     * @requires extension pdo_sqlite
     * @dataProvider scalarBindings
     */
    public function testBindingTypeDoesNotDependOnNeighbouringParameters(mixed $value, mixed $expected, string $kind): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $sql = 'SELECT :v AS got, typeof(:v) AS kind, :other AS tag';
        foreach (['x', ['x', 'string'], 'x'] as $other) {
            self::assertSame(
                [['got' => $expected, 'kind' => $kind, 'tag' => 'x']],
                $client->select($sql, ['v' => $value, 'other' => $other]),
            );
        }
        self::assertSame([$expected], iterator_to_array($client->selectStream('SELECT ?', [$value], true)));
    }

    /** @requires extension pdo_sqlite */
    public function testUnannotatedStreamIsStoredAsBytesAcrossStatementReuse(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE blobs (data BLOB NOT NULL)');
        foreach (["a\0b", '', "\xFF\x01"] as $bytes) {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);
            try {
                $client->insert('INSERT INTO blobs VALUES (?)', [$stream]);
            } finally {
                fclose($stream);
            }
        }
        self::assertSame(["a\0b", '', "\xFF\x01"], array_column(
            $client->select("SELECT data FROM blobs WHERE typeof(data) = 'blob' ORDER BY rowid"), 'data',
        ));
    }

    public function testReturningAStatementReleasesBinaryValuesAndPreservesThePlan(): void
    {
        $held = new \ArrayObject();
        $client = new PdoClient(new SqliteAccess(['db_attributes' => [
            PDO::ATTR_STATEMENT_CLASS => [BinaryBindingProbe::class, [$held]],
        ]]));
        $sql = 'SELECT length(:a) AS size, length(:b) AS extra';
        foreach (["a\0b", "longer"] as $bytes) {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);
            $cursor = $client->selectStream($sql, ['a' => $stream, 'b' => [$bytes, PDO::PARAM_LOB]]);
            try {
                self::assertSame(['size' => strlen($bytes), 'extra' => strlen($bytes)], $cursor->current());
                self::assertCount(2, $held);
            } finally {
                unset($cursor);
                fclose($stream);
            }
            self::assertCount(0, $held);
        }
        self::assertSame(1, $client->statementCacheStats()['hits']);
    }

    /** @requires extension pdo_sqlite */
    public function testFailedBlobCleanupDiscardsTheStatementWithoutRetryingTheWrite(): void
    {
        $client = new PdoClient(new SqliteAccess(['db_attributes' => [
            PDO::ATTR_STATEMENT_CLASS => [BinaryBindingProbe::class, [new \ArrayObject(), true]],
        ]]));
        $client->update('CREATE TABLE sample (data BLOB)');
        $sql = 'INSERT INTO sample VALUES (?)';
        foreach (['one', 'two'] as $value) {
            self::assertSame(1, $client->insert($sql, [[$value, PDO::PARAM_LOB]])['rowCount']);
        }
        self::assertSame(['one', 'two'], array_column($client->select('SELECT data FROM sample ORDER BY rowid'), 'data'));
        self::assertSame(0, $client->statementCacheStats()['hits']);
    }

    /** @requires extension pdo_sqlite */
    public function testFalseExecuteCannotReportAnEarlierSuccessfulRowCount(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $client = new PdoClient(new SqliteAccess([]), pdoFactory: static fn() => $pdo);
        $client->update('CREATE TABLE item (id INTEGER PRIMARY KEY)');
        $sql = 'INSERT INTO item VALUES (?)';
        self::assertSame(1, $client->insert($sql, [1])['rowCount']);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        try {
            $client->insert($sql, [1]);
            self::fail('A failed execute() cannot count as another insertion');
        } catch (\PDOException $e) {
            self::assertSame('23000', $e->errorInfo[0]);
        }
        self::assertSame([['id' => 1]], $client->select('SELECT * FROM item'));
    }

    public static function invalidBindings(): iterable
    {
        yield 'unknown type' => [['007', 'integar']];
        yield 'unknown PDO type' => [[7, 12345]];
        yield 'missing type' => [[7]];
        yield 'too many values' => [[7, 'int', 8]];
        yield 'missing value' => [[]];
        yield 'column map' => [['id' => 7]];
        yield 'nested list' => [[[1, 2], 'string']];
    }

    /**
     * @requires extension pdo_sqlite
     * @dataProvider invalidBindings
     */
    public function testMalformedBindingsCannotSilentlyChangeTheWrittenValue(array $binding): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE item (value TEXT)');
        $sql = 'INSERT INTO item VALUES (:v)';
        $client->insert($sql, ['v' => ['007', 'string']]);
        try {
            $client->insert($sql, ['v' => $binding]);
            self::fail('Malformed PDO binding reached the database');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('PDO', $error->getMessage());
        }
        self::assertSame([['value' => '007']], $client->select('SELECT * FROM item'));
    }

    /** @requires extension pdo_sqlite */
    public function testTracksHitsMissesAndRatio(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite driver is not available');
        }

        $client = new PdoClient(new SqliteAccess([]), null, 8);
        $before = $client->statementCacheStats();

        $client->select('SELECT :v AS value', ['v' => 1]);
        $client->select('SELECT :v AS value', ['v' => 2]);

        $after = $client->statementCacheStats();

        self::assertSame($before['misses'] + 1, $after['misses']);
        self::assertSame($before['hits'] + 1, $after['hits']);
        self::assertGreaterThan(0.0, $after['hitRatio']);
        self::assertSame(8, $after['capacity']);
    }

    public function testTracksEvictionsWhenCacheIsSmall(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite driver is not available');
        }

        $client = new PdoClient(new SqliteAccess([]), null, 1);
        $before = $client->statementCacheStats();

        $client->select('SELECT :a AS value', ['a' => 1]);
        $client->select('SELECT :b AS value', ['b' => 1]);
        $client->select('SELECT :a AS value', ['a' => 2]);

        $after = $client->statementCacheStats();

        self::assertSame($before['misses'] + 3, $after['misses']);
        self::assertGreaterThanOrEqual($before['evictions'] + 1, $after['evictions']);
        self::assertSame(1, $after['capacity']);
    }

    /** @requires extension pdo_sqlite */
    public function testOverlappingStreamsAndCachedSelectKeepSeparateCursors(): void
    {
        $client = new PdoClient(new SqliteAccess([]), null, 1);
        $sql = 'SELECT id FROM (SELECT 1 AS id UNION ALL SELECT 2 UNION ALL SELECT 3) WHERE id >= CAST(:id AS INTEGER) ORDER BY id';
        $client->select($sql, ['id' => 1]);
        $first = $client->selectStream($sql, ['id' => 1]);
        $second = $client->selectStream($sql, ['id' => [2, PDO::PARAM_INT]]);

        $ids = [];
        foreach ($first as $row) {
            $ids[] = (int)$row['id'];
            if (count($ids) === 1) {
                self::assertSame([2, 3], array_column(iterator_to_array($second), 'id'));
                self::assertSame([3], array_column($client->select($sql, ['id' => 3]), 'id'));
            }
        }

        self::assertSame([1, 2, 3], $ids);
        $stats = $client->statementCacheStats();
        self::assertSame(2, $stats['hits']);
        self::assertSame(2, $stats['misses']);
        self::assertSame(1, $stats['size']);
        self::assertSame(0, $stats['evictions']);
    }

    /** @requires extension pdo_sqlite */
    public function testMysqlValidationAndExecutionShareOnePlanWithoutSharingValues(): void
    {
        $client = new PdoClient(new SqliteAccess([]), statementCacheSize: 1);
        (new \ReflectionProperty($client, 'driverName'))->setValue($client, 'mysql');
        $query = 'SELECT :v AS a, :v AS b';
        $client->validateSql($query);
        self::assertSame([['a' => 'one', 'b' => 'one']], $client->select($query, ['v' => 'one']));
        self::assertSame([['a' => null, 'b' => null]], $client->select($query, [':v' => null]));
        self::assertSame(1, $client->statementCacheStats()['misses']);
        self::assertSame(2, $client->statementCacheStats()['hits']);

        $distinct = 'SELECT :v AS a, :v__dup2 AS b';
        self::assertSame([['a' => 'x', 'b' => 'y']], $client->select($distinct, ['v' => 'x', 'v__dup2' => 'y']));
        self::assertSame([['a' => 'two', 'b' => 'two']], $client->select($query, ['v' => 'two']));
        self::assertSame(2, $client->statementCacheStats()['evictions']);
        self::assertSame([['a' => 'left', 'b' => 'right']], $client->select($query, ['left', 'right']));
    }

    /** @requires extension pdo_sqlite */
    public function testRepeatedNamesCannotReuseTypedValuesOnAnIncompleteWrite(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        (new \ReflectionProperty($client, 'driverName'))->setValue($client, 'mysql');
        $client->update('CREATE TABLE sample (a INTEGER, b INTEGER, c INTEGER)');
        $query = 'INSERT INTO sample VALUES (:id, :id, :x)';
        $client->insert($query, ['id' => [1, PDO::PARAM_INT], 'x' => [2, PDO::PARAM_INT]]);

        foreach ([[], ['id' => [3, PDO::PARAM_INT]], ['id' => 4, 'id__dup2' => 0]] as $bad) {
            try {
                $client->insert($query, $bad);
                self::fail('Incomplete binding was accepted');
            } catch (\InvalidArgumentException) {
                self::assertSame([['a' => 1, 'b' => 1, 'c' => 2]], $client->select('SELECT * FROM sample'));
            }
        }
    }

    /** @requires extension pdo_sqlite */
    public function testOnlyIdleStatementsAreReusedAfterEarlyExitOrAbandonment(): void
    {
        $logged = [];
        $client = new PdoClient(new SqliteAccess([]), static function (string $kind) use (&$logged): void {
            $logged[] = $kind;
        });
        $sql = 'SELECT :v AS n UNION ALL SELECT 2';
        $stream = $client->selectStream($sql, ['v' => 'first']);
        self::assertSame(0, $client->statementCacheStats()['size']);
        self::assertSame([], $logged);
        unset($stream);
        self::assertSame(1, $client->statementCacheStats()['size']);
        self::assertSame(['select'], $logged);

        $stream = $client->selectStream($sql, ['v' => 'next']);
        foreach ($stream as $row) {
            self::assertSame('next', $row['n']);
            break;
        }
        self::assertSame(0, $client->statementCacheStats()['size']);
        $client->validateSql($sql);
        self::assertSame(2, $client->statementCacheStats()['misses']);
        $stream->next();
        self::assertSame(2, $stream->current()['n']);
        unset($stream);
        self::assertSame(['select', 'select'], $logged);
        self::assertSame([['n' => 'last'], ['n' => 2]], $client->select($sql, ['v' => 'last']));
        self::assertSame(2, $client->statementCacheStats()['hits']);
    }

    /** @requires extension pdo_sqlite */
    public function testNamedSlotsAreMatchedByKeyIncludingNullsAfterValidation(): void
    {
        $client = new PdoClient(new SqliteAccess([]), statementCacheSize: 1);
        $sql = 'SELECT :a AS a, :b AS b, :c AS c';
        $client->validateSql($sql);
        self::assertSame([['a' => 1, 'b' => 'two', 'c' => null]], $client->select($sql, [
            'a' => [1, PDO::PARAM_INT], 'b' => 'two',
        ]));
        self::assertSame([['a' => 'new', 'b' => null, 'c' => null]], $client->select($sql, [
            'b' => null, 'a' => 'new',
        ]));
        self::assertSame(2, $client->statementCacheStats()['hits']);

        // Same number of values, but a different omitted slot. It must not inherit 'new'.
        $client->validateSql($sql);
        self::assertSame([['a' => null, 'b' => 3, 'c' => 4]], $client->select($sql, [
            'b' => [3, 'int'], 'c' => [4, 'int'],
        ]));
        self::assertSame(2, $client->statementCacheStats()['misses']);
        self::assertSame([['a' => null, 'b' => 6, 'c' => 5]], $client->select($sql, [
            'c' => [5, 'int'], 'b' => [6, 'int'],
        ]));
        self::assertSame(4, $client->statementCacheStats()['hits']);
    }

    /** @requires extension pdo_sqlite */
    public function testCachedStatementBindsEachCurrentValueWithItsCurrentType(): void
    {
        $client = new PdoClient(new SqliteAccess([]), statementCacheSize: 1);
        $sql = 'SELECT typeof(:v) AS kind, :label AS label';
        self::assertSame(['kind' => 'integer', 'label' => 'first'], $client->select($sql, [
            ':v' => [7, 'int'], ':label' => 'first',
        ])[0]);
        self::assertSame(['kind' => 'blob', 'label' => null], $client->select($sql, [
            ':label' => null, ':v' => ["a\0b", PDO::PARAM_LOB],
        ])[0]);
        self::assertSame(['kind' => 'text', 'label' => 'third'], $client->select($sql, [
            ':v' => '7', ':label' => 'third',
        ])[0]);
        self::assertSame(1, $client->statementCacheStats()['misses']);
        self::assertSame(2, $client->statementCacheStats()['hits']);
    }

    /** @requires extension pdo_sqlite */
    public function testReorderedWritesAndChangingSlotsDoNotShareOldValues(): void
    {
        $client = new PdoClient(new SqliteAccess([]), statementCacheSize: 1);
        $client->update('CREATE TABLE t (a INTEGER, b INTEGER)');
        $sql = 'INSERT INTO t (a, b) VALUES (:a, :b)';
        $client->insert($sql, ['a' => [1, 'int'], 'b' => 2]);
        $client->insert($sql, ['b' => [4, PDO::PARAM_INT], 'a' => 3]);
        $client->insert($sql, ['b' => [5, 'int']]);
        $client->insert($sql, ['a' => [6, 'int']]);
        $client->insert($sql, ['a' => null]);
        $client->insert($sql, []);
        self::assertSame([
            ['a' => 1, 'b' => 2], ['a' => 3, 'b' => 4], ['a' => null, 'b' => 5],
            ['a' => 6, 'b' => null], ['a' => null, 'b' => null], ['a' => null, 'b' => null],
        ], $client->select('SELECT * FROM t ORDER BY rowid'));
        self::assertSame(2, $client->statementCacheStats()['hits']);
        self::assertSame(5, $client->statementCacheStats()['misses']);
    }

    /** @requires extension pdo_sqlite */
    public function testMissingParametersCannotInheritPreviouslyBoundValues(): void
    {
        foreach ([0, 128] as $capacity) {
            $client = new PdoClient(new SqliteAccess([]), statementCacheSize: $capacity);
            $query = 'SELECT :a AS a, :b AS b';
            $client->select($query, ['a' => [1, 'int'], 'b' => [2, 'int']]);
            $client->validateSql($query);
            self::assertSame([['a' => 3, 'b' => null]], $client->select($query, ['a' => [3, 'int']]));
            self::assertSame([['a' => null, 'b' => 'new']], iterator_to_array($client->selectStream($query, ['b' => 'new'])));
            $client->update('CREATE TABLE sample (a INTEGER, b INTEGER)');
            $insert = 'INSERT INTO sample VALUES (?, ?)';
            $client->insert($insert, [1, 2]);
            $client->insert($insert, [3]);
            self::assertSame([['a' => 1, 'b' => 2], ['a' => 3, 'b' => null]], $client->select('SELECT * FROM sample'));
        }
    }

    /** @requires extension pdo_sqlite */
    public function testStreamReturnUpdatesLruAndNeverCrossesConnections(): void
    {
        $registry = new ClientRegistry();
        $factory = static fn() => new PdoClient(new SqliteAccess([]), statementCacheSize: 2);
        $registry->register('db', $factory);
        $old = $registry->get('db');
        self::assertInstanceOf(PdoClient::class, $old);
        $sql = 'SELECT :x AS x UNION ALL SELECT 42';
        $old->validateSql($sql);
        $old->validateSql('SELECT 2');
        $stream = $old->selectStream($sql, ['x' => 1]);
        $old->validateSql('SELECT 3');
        self::assertSame(0, $old->statementCacheStats()['evictions']);
        $registry->register('db', $factory);
        $new = $registry->get('db');
        self::assertInstanceOf(PdoClient::class, $new);
        self::assertSame([['x' => 1], ['x' => 42]], iterator_to_array($stream));
        self::assertSame(1, $old->statementCacheStats()['evictions']);
        $old->validateSql('SELECT 3');
        self::assertSame(2, $old->statementCacheStats()['hits']);
        self::assertSame(0, $new->statementCacheStats()['size']);
        self::assertSame([['x' => 4], ['x' => 42]], iterator_to_array($new->selectStream($sql, ['x' => 4])));
        self::assertSame(1, $new->statementCacheStats()['misses']);
    }

    /** @requires extension pdo_sqlite */
    public function testDisabledCacheAndDirectQueriesNeverHoldStatements(): void
    {
        foreach ([0, 128] as $capacity) {
            $client = new PdoClient(new SqliteAccess([]), statementCacheSize: $capacity);
            $initial = $client->statementCacheStats();
            foreach ([null, []] as $bind) {
                self::assertSame([['x' => 1]], iterator_to_array($client->selectStream('SELECT 1 AS x', $bind)));
            }
            if ($capacity === 0) {
                self::assertSame([], iterator_to_array($client->selectStream('SELECT 1 WHERE :x IS NULL', ['x' => 1])));
            }
            self::assertSame($initial, $client->statementCacheStats());
        }
    }

    /** @requires extension pdo_sqlite */
    public function testColumnModeEndsWithItsCursorIncludingEmptyResultsAndConsumerErrors(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $sql = 'SELECT :v AS v, 1 AS pos UNION ALL SELECT NULL, 2 UNION ALL SELECT 0, 3';
        self::assertSame(['', null, 0], iterator_to_array($client->selectStream($sql, ['v' => ''], true)));
        $stream = $client->selectStream($sql, ['v' => 1], true);
        try {
            $stream->throw(new \LogicException('stop'));
            self::fail('Expected an interrupted stream');
        } catch (\LogicException $e) {
            self::assertSame('stop', $e->getMessage());
        }
        self::assertSame(['v' => 'x', 'pos' => 1], $client->select($sql, ['v' => 'x'])[0]);
        self::assertSame(2, $client->statementCacheStats()['hits']);
        $empty = 'SELECT :v AS v WHERE 1=0';
        self::assertSame([], iterator_to_array($client->selectStream($empty, ['v' => 8], true)));
        self::assertSame([], iterator_to_array($client->selectStream($empty, ['v' => 0])));
        self::assertSame(3, $client->statementCacheStats()['hits']);
    }

    /** @requires extension pdo_sqlite */
    public function testFailedExecutionIsDiscardedAndLogged(): void
    {
        $calls = 0;
        $client = new PdoClient(new SqliteAccess([]), static function () use (&$calls): void {
            ++$calls;
        });
        $sql = 'SELECT :x AS n';
        $client->validateSql($sql);
        try {
            $client->selectStream($sql, ['bad' => 1]);
            self::fail('Expected an immediate bind error');
        } catch (\PDOException) {
            self::assertSame(0, $client->statementCacheStats()['size']);
            self::assertSame(1, $calls);
        }
        self::assertSame([['n' => 'ok']], iterator_to_array($client->selectStream($sql, ['x' => 'ok'])));
        self::assertSame(2, $calls);
    }
}

/** Track which LOB slots on the actual SQLite cursor still retain their payloads. */
final class BinaryBindingProbe extends \PDOStatement
{
    private function __construct(private readonly \ArrayObject $held, private readonly bool $failReset = false) {}

    #[\Override]
    public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        if ($this->failReset && $type === PDO::PARAM_NULL) {
            throw new \PDOException('Refused to clear LOB');
        }
        $ok = parent::bindValue($param, $value, $type);
        if ($ok && $type === PDO::PARAM_LOB && $value !== null) {
            $this->held[$param] = strlen($value);
        } elseif ($ok) {
            unset($this->held[$param]);
        }
        return $ok;
    }
}
