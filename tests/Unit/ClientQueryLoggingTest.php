<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\HttpClient;
use Archetype\Database\HttpTransportInterface;
use Archetype\Database\HttpTransportResponse;
use Archetype\Database\PdoClient;
use Archetype\Database\SimpleHttpAccess;
use Archetype\Diagnostics\QueryLogger;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

final class ClientQueryLoggingTest extends TestCase
{
    public static function observedStatements(): iterable
    {
        yield 'read' => ['select', 'SELECT id FROM log_test'];
        yield 'cursor' => ['selectStream', 'SELECT id FROM log_test'];
        yield 'insert' => ['insert', 'INSERT INTO log_test VALUES (2)'];
        yield 'update' => ['update', 'UPDATE log_test SET id = 2'];
        yield 'delete' => ['delete', 'DELETE FROM log_test'];
    }

    /**
     * @requires extension pdo_sqlite
     * @dataProvider observedStatements
     */
    public function testAReplacedScopeInvalidatesTheStatementResult(string $method, string $sql): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE log_test (id INTEGER PRIMARY KEY)');
        $db->insert('INSERT INTO log_test VALUES (1)');
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $db->setLogger(static function () use ($tx): never {
            $tx->rollBack();
            $tx->beginTransaction();
            throw new \RuntimeException('Sink unavailable');
        });
        try {
            $result = $db->{$method}($sql);
            if ($method === 'selectStream') {
                iterator_to_array($result);
            }
            self::fail('The SQL result belongs to the original transaction.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('transaction level', $e->getMessage());
        }
        $db->setLogger(null);
        self::assertTrue($tx->rollBack());
        self::assertSame([['id' => 1]], $db->select('SELECT id FROM log_test'));
    }

    /** @requires extension pdo_sqlite */
    public function testStatementFailureTakesPrecedenceWhenLoggerEndsTheScope(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $db->setLogger(static fn() => $tx->rollBack());
        try {
            $db->select('SELECT * FROM missing_table');
            self::fail('Expected a missing table');
        } catch (\PDOException $e) {
            self::assertStringContainsString('missing_table', $e->getMessage());
        }
        self::assertSame(0, $tx->getLevel());
    }

    /** @requires extension pdo_sqlite */
    public function testLoggerCanReleaseItsOwnSavepoint(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $seen = null;
        $db->setLogger(static function () use ($tx, $db, &$seen): void {
            $tx->beginTransaction();
            $seen = $db->select('SELECT 2 AS id');
            $tx->commit();
        });
        self::assertSame([['id' => 1]], $db->select('SELECT 1 AS id'));
        self::assertSame([['id' => 2]], $seen);
        self::assertTrue($tx->rollBack());
    }

    /** @requires extension pdo_sqlite */
    public function testLoggerCannotReplaceTheResultOfACommittedWriteOrAnSqlError(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE log_test (id INTEGER PRIMARY KEY)');
        $events = [];
        $db->setLogger(static function (string $kind) use (&$events): never {
            $events[] = $kind;
            throw new \RuntimeException('Sink unavailable');
        });

        self::assertSame(1, $db->insert('INSERT INTO log_test VALUES (1)')['rowCount']);
        try {
            $db->insert('INSERT INTO log_test VALUES (1)');
            self::fail('Expected a duplicate key');
        } catch (\PDOException $e) {
            self::assertSame('23000', $e->getCode());
        }
        self::assertSame([['id' => 1]], $db->select('SELECT id FROM log_test'));
        self::assertSame(['insert', 'insert', 'select'], $events);
    }

    /** @requires extension pdo_sqlite */
    public function testLoggerCannotReplaceAnExceptionFromTheStreamConsumer(): void
    {
        $db = new PdoClient(new SqliteAccess([]), static function (...$args): never {
            throw new \RuntimeException('Sink unavailable');
        });
        $cursor = $db->selectStream('SELECT 1 UNION ALL SELECT 2');
        try {
            $cursor->throw(new \LogicException('Stop consuming'));
            self::fail('Expected the original exception');
        } catch (\LogicException $e) {
            self::assertSame('Stop consuming', $e->getMessage());
        }
        self::assertSame([1, 2], iterator_to_array($db->selectStream('SELECT 1 UNION ALL SELECT 2', firstColumn: true)));
    }

    public function testLoggerCanRunASqlQueryWithoutLoggingItself(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $queries = [];
        $client->setLogger(static function (string $kind, string $sql) use ($client, &$queries): void {
            $queries[] = $sql;
            if (count($queries) <= 2) {
                $client->select('SELECT 42');
            }
        });

        $client->select('SELECT 1');
        $client->select('SELECT 2');
        self::assertSame(['SELECT 1', 'SELECT 2'], $queries);
    }

    public function testHttpResponseStillReachesTheCallerWhenTheLoggerThrows(): void
    {
        $transport = $this->createMock(HttpTransportInterface::class);
        $transport->expects(self::once())->method('postJson')->willReturn(new HttpTransportResponse(200, '{"rowCount":1}'));
        $client = new HttpClient(
            $transport,
            new SimpleHttpAccess('remote', 'https://example.test'),
            logger: static fn() => throw new \RuntimeException('Sink unavailable'),
        );

        self::assertSame(1, $client->delete('DELETE FROM t')['rowCount']);
    }

    public function testHttpUsesCurrentLoggerAndKeepsTheFourArgumentContract(): void
    {
        $transport = $this->createStub(HttpTransportInterface::class);
        $transport->method('postJson')->willReturn(new HttpTransportResponse(200, '{"rowCount":1}'));
        $calls = [];
        $client = new HttpClient(
            $transport,
            new SimpleHttpAccess('remote', 'https://example.test'),
            logger: static function ($kind, $query, $params, $connection) use (&$calls): void {
                $calls[] = func_get_args();
            },
        );
        $client->update('UPDATE t SET a = :a', ['a' => null]);
        $client->setLogger(static function (...$args) use (&$calls): void {
            $calls[] = $args;
        });
        $client->delete('DELETE FROM t');
        $client->setLogger(null);
        $client->insert('INSERT INTO t DEFAULT VALUES');

        self::assertCount(2, $calls);
        self::assertSame(['update', 'UPDATE t SET a = :a', ['a' => null], 'remote'], $calls[0]);
        self::assertSame(['delete', 'DELETE FROM t', null, 'remote'], array_slice($calls[1], 0, 4));
        self::assertCount(5, $calls[1]);
        self::assertIsFloat($calls[1][4]);
    }

    public function testHttpWritesPreservePathCountPrecedenceAndLogFailuresOnce(): void
    {
        foreach (['update', 'delete'] as $operation) {
            $sql = strtoupper($operation) . ' example';
            $requests = $events = [];
            $responses = ['{"rowCount":"0","affected":9}', '{"rowCount":null,"affected":"2"}', '{}', '{'];
            $transport = $this->createStub(HttpTransportInterface::class);
            $transport->method('postJson')->willReturnCallback(
                static function (string $uri, array $headers, string $json) use (&$requests, &$responses): HttpTransportResponse {
                    $requests[] = [$uri, $json];
                    return new HttpTransportResponse(200, array_shift($responses));
                },
            );
            $client = new HttpClient(
                $transport, new SimpleHttpAccess('remote', 'https://example.test/'),
                logger: static function ($kind, $query, $params, $connection) use (&$events): void {
                    $events[] = [$kind, $query, $params, $connection];
                },
            );
            self::assertSame(['rowCount' => 0], $client->$operation($sql, ['v' => 1]));
            self::assertSame(['rowCount' => 2], $client->$operation($sql));
            self::assertSame(['rowCount' => 0], $client->$operation($sql));
            try {
                $client->$operation($sql);
                self::fail('Malformed JSON must fail');
            } catch (\RuntimeException $failure) {
                self::assertInstanceOf(\JsonException::class, $failure->getPrevious());
            }
            $url = 'https://example.test/' . $operation;
            self::assertSame([
                [$url, '{"query":"' . $sql . '","bind":{"v":1}}'],
                ...array_fill(0, 3, [$url, '{"query":"' . $sql . '","bind":{}}']),
            ], $requests);
            self::assertSame([
                [$operation, $sql, ['v' => 1], 'remote'],
                ...array_fill(0, 3, [$operation, $sql, null, 'remote']),
            ], $events);
        }
    }

    /** @requires extension pdo_sqlite */
    public function testOverlappingCursorsLogOnCloseWithTheirOwnParameters(): void
    {
        $calls = [];
        $client = new PdoClient(
            new SqliteAccess(['connection_name' => 'local']),
            new QueryLogger(static function ($kind, $query, $params, $connection, $ms) use (&$calls): void {
                $calls[] = func_get_args();
            }),
        );
        $sql = 'SELECT :a AS a, :b AS b';
        $outer = ['a' => 'one', 'b' => null];
        $inner = ['b' => 'two', 'a' => null];
        $stream = $client->selectStream($sql, $outer, true);
        self::assertSame([], $calls);
        self::assertSame([['a' => null, 'b' => 'two']], $client->select($sql, $inner));
        self::assertCount(1, $calls);
        unset($stream);
        self::assertCount(2, $calls);
        foreach ([$inner, $outer] as $index => $params) {
            self::assertSame(['select', $sql, $params, 'local'], array_slice($calls[$index], 0, 4));
            self::assertIsFloat($calls[$index][4]);
            self::assertGreaterThanOrEqual(0, $calls[$index][4]);
        }
        self::assertGreaterThanOrEqual($calls[0][4], $calls[1][4]);
    }

    /** @requires extension pdo_sqlite */
    public function testReplacingFourArgumentLoggerKeepsTimingForAnOpenCursor(): void
    {
        $oldCalls = 0;
        $client = new PdoClient(new SqliteAccess([]), static function ($kind, $sql, $args, $name) use (&$oldCalls): void {
            ++$oldCalls;
        });
        $stream = $client->selectStream('SELECT 1');
        $duration = null;
        $client->setLogger(static function ($kind, $sql, $args, $name, ?float $ms) use (&$duration): void {
            $duration = $ms;
        });
        unset($stream);
        self::assertSame(0, $oldCalls);
        self::assertIsFloat($duration);
    }

    /** @requires extension pdo_sqlite */
    public function testOnlyTheLoggerAtCursorCloseReceivesAnEvent(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $calls = [];
        $stream = $client->selectStream('SELECT 1');
        $client->setLogger(static function ($kind, $sql, $params, $name, ?float $ms) use (&$calls): void {
            $calls[] = [$sql, $ms];
        });
        unset($stream);

        $stream = $client->selectStream('SELECT 2');
        $client->setLogger(null);
        unset($stream);
        self::assertSame([['SELECT 1', null]], $calls);
    }

    /** @requires extension pdo_sqlite */
    public function testStaticMethodStringWorksAsLoggerAndDiagnosticSink(): void
    {
        set_error_handler(static function (int $level, string $message): never {
            throw new \ErrorException($message, 0, $level);
        }, E_DEPRECATED);
        try {
            $callback = self::class.'::checkEvent';
            $client = new PdoClient(new SqliteAccess([]), $callback);
            $client->select('SELECT 1');
            $client->setLogger(new QueryLogger($callback));
            $client->select('SELECT 1');
        } finally {
            restore_error_handler();
        }
    }

    public static function checkEvent(string $kind, string $query, ?array $params, string $connection, ?float $ms): void
    {
        self::assertSame(['select', 'SELECT 1', null, 'default'], [$kind, $query, $params, $connection]);
        self::assertIsFloat($ms);
    }
}
