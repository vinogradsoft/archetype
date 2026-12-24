<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\Client;
use Archetype\Database\PdoClient;
use Archetype\Query\BindableQuery;
use Archetype\Query\Query;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

final class QueryBuilderTest extends TestCase
{
    /**
     * @group security
     * @dataProvider conditionKinds
     */
    public function testSqliteConditionsKeepTheSameBoundariesWhenEmbedded(string $method): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE items (id INT, tenant INT)');
        $client->insert('INSERT INTO items VALUES (1, 2), (2, 1), (2, 1), (3, 1)');
        $aggregate = $method === 'having';
        $columns = $aggregate ? 'id, COUNT(*) AS n' : 'id';
        $group = $aggregate ? ' GROUP BY id, tenant' : '';
        $head = "SELECT {$columns} FROM items{$group} " . strtoupper($method) . ' ';
        $expected = $client->select($head . '(id = 1 OR id = 2) AND tenant = 1');
        self::assertSame($aggregate ? [['id' => 2, 'n' => 2]] : [['id' => 2], ['id' => 2]], $expected);
        $queries = [];
        $client->setLogger(static function ($kind, $sql, $bind) use (&$queries): void {
            $queries[] = [$sql, $bind];
        });
        $query = Query::select($columns, SqlDialect::Sqlite)->from('items');
        if ($aggregate) {
            $query->groupBy('id, tenant');
        }
        $query->$method("id = ? --don't count this line\n OR id = 2", [1])->$method('tenant = ?', [1]);
        self::assertSame($expected, $query->fetchAll($client));
        self::assertSame([[(string)$query, ['__qb0' => 1, '__qb1' => 1]]], $queries);

        $outer = Query::select('id', SqlDialect::Sqlite)->from('items')
            ->where('id IN (SELECT id FROM (?) nested_items)', [$query])->where('id > ?', [0]);
        self::assertSame([['id' => 2], ['id' => 2]], $outer->fetchAll($client));
        self::assertCount(2, $queries);
        self::assertSame([(string)$outer, ['__qbs0___qb0' => 1, '__qbs0___qb1' => 1, '__qb0' => 0]], $queries[1]);
    }

    public static function conditionKinds(): iterable
    {
        yield ['where'];
        yield ['having'];
    }

    /** @group security */
    public function testAmbiguousInputRequiresADialectBeforeModifyingTheBuilder(): void
    {
        $query = Query::select('id')->from('items')->where('id > ?', [0]);
        $before = (string)$query;
        foreach (["id = ? --note'\n OR id = 2", "id = ? #hidden\n OR id = 2", 'id = ? /* a /* b */ OR c */'] as $sql) {
            try {
                $query->where($sql, [1]);
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('dialect', $error->getMessage());
                self::assertSame($before, (string)$query);
                self::assertSame(['__qb0' => 0], $query->getBindParams());
                continue;
            }
            self::fail('Accepted ambiguous SQL');
        }
    }

    public function testLineCommentsAndQuotedQuestionMarksDoNotConsumeTheNextBinding(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $query = Query::select('id', SqlDialect::Sqlite)->from('(SELECT 2 AS id) items')
            ->where("id = ? --don't bind ?\n OR id = ?", [1, 2])
            ->where("('?' = '?' OR id = ?) /* ? */ --next", [3])
            ->orderBy('id')->limit(1);
        self::assertSame(['__qb0' => 1, '__qb1' => 2, '__qb2' => 3, '__qbL' => 1], $query->getBindParams());
        self::assertSame([['id' => 2]], $query->fetchAll($client));
    }

    public function testOneConditionCanBeRenderedAndThenExtended(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE items (id INT, tenant INT)');
        $client->insert('INSERT INTO items VALUES (1, 2), (2, 1), (3, 1)');
        $query = Query::select('id')->from('items')->where('id = ? OR id = ?', [1, 2])->orderBy('id');
        self::assertSame('SELECT id FROM items WHERE (id = :__qb0 OR id = :__qb1) ORDER BY id', (string)$query);
        self::assertSame($client->select('SELECT id FROM items WHERE id = 1 OR id = 2 ORDER BY id'), $query->fetchAll($client));
        $query->where("(tenant = ? AND 'OR' = 'OR') /* OR */", [1]);
        self::assertSame("SELECT id FROM items WHERE (id = :__qb0 OR id = :__qb1) AND (tenant = :__qb2 AND 'OR' = 'OR') /* OR */ ORDER BY id",
            (string)$query);
        self::assertSame(['__qb0' => 1, '__qb1' => 2, '__qb2' => 1], $query->getBindParams());
        self::assertSame([['id' => 2]], $query->fetchAll($client));
    }

    /** @group security */
    public function testLineCommentsCannotHideTheFollowingClause(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE items (id INT, tenant INT)');
        $db->insert('INSERT INTO items VALUES (1, 2), (2, 1), (3, 1)');
        $query = Query::select('id -- field')->from('items -- source')
            ->where('tenant = 1 -- first')->where('id >= 2 -- second')
            ->groupBy('id -- group')->having('id < 3 -- tail')->orderBy('id -- ordering')->limit(1);
        self::assertSame([['id' => 2]], $query->fetchAll($db));
        self::assertSame([['id' => 2]], Query::select('id')->from('items -- rows')->where('tenant = 1')
            ->orderBy('id')->limit(1)->fetchAll($db));
        self::assertSame([['id' => 2]], Query::select('a.id')->from('items a')
            ->join('JOIN items b ON a.id = b.id -- pairs')->where('a.tenant = 1')
            ->groupBy('a.id -- groups')->having('a.id = 2')->fetchAll($db));
    }

    /** @group security */
    public function testIncompleteAndExecutableCommentsFailBeforeTheClientCall(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('select');
        foreach ([
            fn() => Query::select()->from('items')->where('id = 1 /*')->where('tenant = 1'),
            fn() => Query::select()->from('items /*')->where('tenant = 1'),
            fn() => Query::select()->from('items')->where('id IN (?)', [new RawExpression('SELECT 1 /*')]),
            fn() => Query::select()->from('items')->where("id = 'text"),
            fn() => Query::select()->from('items')->where('id = 1 /*! OR id = 2 */')->where('tenant = 1'),
            fn() => Query::select()->from('items')->having('COUNT(*) > 1 /*! + ? */'),
            fn() => Query::select()->from('items /*! IGNORE INDEX (i) */'),
            fn() => Query::select('*', SqlDialect::MariaDb)->from('items')->where('id = 1 /*M! + ? */'),
        ] as $build) {
            try {
                $build()->fetchAll($client);
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('ambiguous', $error->getMessage());
                continue;
            }
            self::fail('Expected an ambiguous SQL error');
        }
    }

    public function testPositionalMarkersMustStayIndependent(): void
    {
        foreach (['id = ?1', 'id = ?suffix', 'id = ? AND tenant = :__qb0', 'id = ?(suffix)', 'id = ? AND tenant = @id'] as $sql) {
            $query = Query::select('id', SqlDialect::Sqlite)->from('items');
            try {
                $query->where($sql, [2]);
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('parameter', $error->getMessage());
                self::assertSame([], $query->getBindParams());
                self::assertSame('SELECT id FROM items', (string)$query);
                continue;
            }
            self::fail('Expected invalid marker to fail');
        }
    }

    /** @group security */
    public function testPortableQueriesRejectDriverSpecificParametersBeforeRendering(): void
    {
        foreach ([
            fn() => Query::select('id')->from('items')->where('id = @id'),
            fn() => Query::select('id')->from('items')->having('id = $id'),
            fn() => Query::raw('SELECT ?::int', [1]),
            fn() => Query::raw("SELECT doc ?? 'key'"),
            fn() => Query::raw('SELECT ?(key)', [1]),
            fn() => Query::select('id')->from('items')->where('id = ?suffix', [Query::raw('?', [1])]),
            fn() => Query::select('id')->from('items')->where('id IN (?)', [new RawExpression('SELECT :id::int', ['id' => 1])]),
            fn() => Query::select(':__qb0')->from('items')->where('id = ?', [1]),
            fn() => Query::select('id')->from('items')->orderBy(':__qbL')->limit(1),
        ] as $build) {
            try {
                $build();
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('parameter', $error->getMessage());
                continue;
            }
            self::fail('Expected an unsupported parameter');
        }
    }

    public function testAUnionUsesTheDialectOfItsPartsForEveryProjection(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $sql = "SELECT ? AS id --don't bind ?\n";
        $query = Query::unionAll(
            new RawExpression("SELECT :id AS id --don't bind :other", [':id' => 1]),
            Query::raw($sql, [2], SqlDialect::Sqlite),
            Query::select('id', SqlDialect::Sqlite)->from('(SELECT 3 AS id) t')->where('id = ?', [3]),
        )->orderBy('[id]');
        self::assertSame([1, 2, 3], array_column($query->fetchAll($db), 'id'));
        self::assertSame(['__qbu0_id' => 1, '__qbu1___qbr0' => 2, '__qbu2___qb0' => 3], $query->getBindParams());
        $nested = Query::select('id', SqlDialect::Sqlite)->from('(SELECT 2 AS id) t')->where('id IN (?)', [$query]);
        self::assertSame([['id' => 2]], $nested->fetchAll($db));
    }

    public function testConflictingSyntaxFailsBeforeExecutionOrEmbedding(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $calls = 0;
        $db->setLogger(static function () use (&$calls): void { ++$calls; });
        $pg = Query::select('id', SqlDialect::PgSql)->from('(SELECT 1 AS id) t');
        $sqlite = Query::select('id', SqlDialect::Sqlite)->from('(SELECT 2 AS id) t');
        foreach ([
            fn() => $pg->fetchAll($db),
            fn() => Query::union($pg, $sqlite),
            fn() => $sqlite->where('id IN (?)', [$pg]),
            fn() => $sqlite->where('id IN (?)', [Query::raw('SELECT ?', [1], SqlDialect::MySql)]),
        ] as $operation) {
            try {
                $operation();
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('dialect', $error->getMessage());
                self::assertSame(0, $calls);
                self::assertSame('SELECT id FROM (SELECT 2 AS id) t', (string)$sqlite);
                self::assertSame([], $sqlite->getBindParams());
                continue;
            }
            self::fail('Expected incompatible query dialects');
        }
        $compatible = Query::union(
            Query::raw('SELECT ? AS n', [1], SqlDialect::MariaDb),
            Query::raw('SELECT ? AS n', [2], SqlDialect::MySql),
        );
        self::assertSame(['__qbu0___qbr0' => 1, '__qbu1___qbr0' => 2], $compatible->getBindParams());
    }

    public function testOffsetWithoutAnExplicitLimitWorksOnSqlite(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE items (id INT)');
        $client->insert('INSERT INTO items VALUES (1), (2), (3)');
        $query = Query::select('id')->from('items')->orderBy('id')->offset(1);
        self::assertSame([2, 3], array_column($query->fetchAll($client), 'id'));
        self::assertSame(['id' => 2], $query->fetchOne($client));
        self::assertSame([2, 3], array_column($query->fetchAll($client), 'id'));
        self::assertSame([2], array_column($query->limit(1)->fetchAll($client), 'id'));
        self::assertSame([1], array_column($query->offset(-1)->fetchAll($client), 'id'));
    }

    public function testSingleRowReadsRespectAnEmptyLimit(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $query = Query::select('id')->from('(SELECT 42 AS id) items');
        foreach ([0, -1] as $limit) {
            self::assertSame([], $query->limit($limit)->fetchAll($client));
            self::assertNull($query->fetchOne($client));
            self::assertSame(0, $query->fetchInt($client));
        }
    }

    public function testConjunctionOfDisjunctionsPreservesFilterBoundaries(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE items (id INT, tenant_id INT)');
        $client->update('INSERT INTO items VALUES (1, 4), (2, 5), (3, 5)');
        $query = Query::select('id')->from('items')
            ->where('id = ? OR id = ?', [1, 2])
            ->where('tenant_id = ? OR tenant_id = ?', [5, 6]);
        self::assertSame([['id' => 2]], $query->fetchAll($client));
        $query = Query::select('id')->from('items')->groupBy('id')
            ->having('id = ? OR id = ?', [1, 2])
            ->having('id > ?', [1]);
        self::assertSame([['id' => 2]], $query->fetchAll($client));
    }

    public function testLiteralsAndCommentsAreNotPositionalParameters(): void
    {
        $condition = <<<'SQL'
label = '?' AND other = $$?$$ AND id = ? /* ? */ AND data ?? 'id'
SQL;
        $raw = Query::raw($condition, [7], SqlDialect::PgSql);
        self::assertSame(str_replace('id = ?', 'id = :__qbr0', $condition), (string)$raw);
        $query = Query::select('id', SqlDialect::PgSql)->from('items')->where($condition, [9]);
        self::assertSame('SELECT id FROM items WHERE ' . str_replace('id = ?', 'id = :__qb0', $condition), (string)$query);
        self::assertSame(['__qb0' => 9], $query->getBindParams());
    }

    public function testInvalidConditionsLeaveTheBuilderReusable(): void
    {
        $query = Query::select()->from('items')->where('id > ?', [1]);
        foreach ([['a = ? AND b = ?', [2]], ['a = ?', []], ['a = ?', [2, 3]]] as [$sql, $params]) {
            try {
                $query->where($sql, $params);
                self::fail('Expected a parameter count error');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('bind parameters', $e->getMessage());
            }
            self::assertSame(['__qb0' => 1], $query->getBindParams());
        }
        $query->where('b = ?', [4]);
        self::assertSame(['__qb0' => 1, '__qb1' => 4], $query->getBindParams());
    }

    /** @group security */
    public function testSetOperatorsCannotChangeTheQueryThroughACondition(): void
    {
        $query = Query::select('id')->from('items')->where('visible = ?', [1]);
        foreach (['UNION', 'INTERSECT', 'EXCEPT'] as $operator) {
            try {
                $query->where("active = ? {$operator} SELECT id FROM items", [2]);
                self::fail('Expected a predicate error');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('predicate', $error->getMessage());
            }
        }
        $query->where('id IN (SELECT ? UNION SELECT ?)', [3, 4]);
        self::assertSame('SELECT id FROM items WHERE visible = :__qb0 AND id IN (SELECT :__qb1 UNION SELECT :__qb2)', (string)$query);
        self::assertSame(['__qb0' => 1, '__qb1' => 3, '__qb2' => 4], $query->getBindParams());
    }

    public function testSubqueryRemapsOnlyActualParametersInOnePass(): void
    {
        $sub = new RawExpression("SELECT ':x' AS label, :x AS a, :__qbs0_x AS b /* :x */", ['x' => 1, '__qbs0_x' => 2]);
        $query = Query::select()->from('items')->where('EXISTS (?)', [$sub]);
        self::assertSame("SELECT * FROM items WHERE EXISTS (SELECT ':x' AS label, :__qbs0_x AS a, :__qbs0___qbs0_x AS b /* :x */)", (string)$query);
        self::assertSame(['__qbs0_x' => 1, '__qbs0___qbs0_x' => 2], $query->getBindParams());
    }

    public function testUnionWithLocalLimitsExecutesOnSqlite(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE items (id INT)');
        $client->update('INSERT INTO items VALUES (1), (2), (3)');
        $query = Query::unionAll(
            Query::select('id')->from('items')->orderBy('id')->limit(1),
            Query::select('id')->from('items')->orderBy('id DESC')->limit(1),
        )->orderBy('id');
        self::assertSame([['id' => 1], ['id' => 3]], $query->fetchAll($client));
    }

    public function testImplementsBindableQuery(): void
    {
        $q = Query::select('id')->from('users');
        $this->assertInstanceOf(BindableQuery::class, $q);
        $this->assertInstanceOf(\Stringable::class, $q);
    }

    public function testSelectBuild(): void
    {
        $q = Query::select('id, name')->from('users');
        $this->assertSame('SELECT id, name FROM users', (string)$q);
    }

    public function testDefaultSelectStar(): void
    {
        $q = Query::select()->from('orders');
        $this->assertSame('SELECT * FROM orders', (string)$q);
    }

    public function testWhereBindParams(): void
    {
        $q = Query::select('id')->from('users')->where('status = ?', ['active']);
        $sql = (string)$q;
        $bind = $q->getBindParams();

        $this->assertSame('SELECT id FROM users WHERE status = :__qb0', $sql);
        $this->assertSame(['__qb0' => 'active'], $bind);
    }

    public function testMultipleWheres(): void
    {
        $q = Query::select('id')
            ->from('users')
            ->where('status = ?', ['active'])
            ->where('role = ?', ['admin']);

        $sql = (string)$q;
        $bind = $q->getBindParams();

        $this->assertSame('SELECT id FROM users WHERE status = :__qb0 AND role = :__qb1', $sql);
        $this->assertSame(['__qb0' => 'active', '__qb1' => 'admin'], $bind);
    }

    public function testWhereWithMultiplePositionalParams(): void
    {
        $q = Query::select('id')
            ->from('users')
            ->where('age BETWEEN ? AND ?', [18, 65]);

        $sql = (string)$q;
        $bind = $q->getBindParams();

        $this->assertSame('SELECT id FROM users WHERE age BETWEEN :__qb0 AND :__qb1', $sql);
        $this->assertSame(['__qb0' => 18, '__qb1' => 65], $bind);
    }

    public function testWhereWithoutParams(): void
    {
        $q = Query::select('id')->from('users')->where('deleted_at IS NULL');
        $this->assertSame('SELECT id FROM users WHERE deleted_at IS NULL', (string)$q);
        $this->assertSame([], $q->getBindParams());
    }

    public function testJoin(): void
    {
        $q = Query::select('u.id, o.total')
            ->from('users u')
            ->join('JOIN orders o ON o.user_id = u.id');

        $this->assertSame('SELECT u.id, o.total FROM users u JOIN orders o ON o.user_id = u.id', (string)$q);
    }

    public function testGroupByOrderBy(): void
    {
        $q = Query::select('status, COUNT(*)')
            ->from('users')
            ->groupBy('status')
            ->orderBy('COUNT(*) DESC');

        $this->assertSame('SELECT status, COUNT(*) FROM users GROUP BY status ORDER BY COUNT(*) DESC', (string)$q);
    }

    public function testLimitOffsetBind(): void
    {
        $q = Query::select('id')->from('users')->limit(10)->offset(20);
        $sql = (string)$q;
        $bind = $q->getBindParams();

        $this->assertSame('SELECT id FROM users LIMIT :__qbL OFFSET :__qbO', $sql);
        $this->assertSame(['__qbL' => 10, '__qbO' => 20], $bind);
    }

    public function testLimitOnlyBind(): void
    {
        $q = Query::select('id')->from('users')->limit(5);
        $bind = $q->getBindParams();

        $this->assertStringContainsString('LIMIT :__qbL', (string)$q);
        $this->assertStringNotContainsString('OFFSET', (string)$q);
        $this->assertSame(['__qbL' => 5], $bind);
    }

    public function testEmptyWhereSkipped(): void
    {
        $q = Query::select('id')->from('users');
        $this->assertStringNotContainsString('WHERE', (string)$q);
    }

    public function testGetBindParams(): void
    {
        $q = Query::select('id')
            ->from('users')
            ->where('a = ?', [1])
            ->where('b = ?', ['two'])
            ->limit(10);

        $bind = $q->getBindParams();

        $this->assertSame([
            '__qb0' => 1,
            '__qb1' => 'two',
            '__qbL' => 10,
        ], $bind);
    }

    public function testFromRequiredForToString(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Query requires FROM clause');

        (string)Query::select('id');
    }

    public function testFetchAllDirect(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('select')
            ->with(
                'SELECT id FROM users WHERE status = :__qb0',
                ['__qb0' => 'active']
            )
            ->willReturn([['id' => 1], ['id' => 2]]);

        $q = Query::select('id')->from('users')->where('status = ?', ['active']);
        $rows = $q->fetchAll($client);

        $this->assertSame([['id' => 1], ['id' => 2]], $rows);
    }

    public function testFetchOne(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('select')
            ->willReturn([['id' => 42, 'name' => 'Alice']]);

        $q = Query::select('id, name')->from('users');
        $row = $q->fetchOne($client);

        $this->assertSame(['id' => 42, 'name' => 'Alice'], $row);
    }

    public function testFetchOneReturnsNullWhenEmpty(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('select')
            ->willReturn([]);

        $q = Query::select('id')->from('users')->where('id = ?', [999]);
        $this->assertNull($q->fetchOne($client));
    }

    public function testFetchInt(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('select')
            ->willReturn([['cnt' => '42']]);

        $q = Query::select('COUNT(*) AS cnt')->from('users');
        $this->assertSame(42, $q->fetchInt($client));
    }

    public function testFetchIntReturnsZeroWhenEmpty(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('select')
            ->willReturn([]);

        $q = Query::select('COUNT(*)')->from('users')->where('1 = 0');
        $this->assertSame(0, $q->fetchInt($client));
    }

    public function testFetchAllWithNoBind(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('select')
            ->with('SELECT * FROM users', null)
            ->willReturn([]);

        $q = Query::select()->from('users');
        $q->fetchAll($client);
    }

    public function testFetchOneDoesNotMutateLimit(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('select')->willReturn([['id' => 1]]);

        $q = Query::select('id')->from('users')->limit(50);
        $q->fetchOne($client);

        // After fetchOne, the original limit should be restored
        $this->assertSame(50, $q->getBindParams()['__qbL']);
    }

    public function testFetchOnePreservesLimitWhenSelectThrows(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('select')
            ->with('SELECT id FROM users LIMIT :__qbL', ['__qbL' => 1])
            ->willThrowException(new \RuntimeException('select failed'));

        $query = Query::select('id')->from('users')->limit(50);
        try {
            $query->fetchOne($client);
            self::fail('Expected select to fail.');
        } catch (\RuntimeException $e) {
            self::assertSame('select failed', $e->getMessage());
        }

        self::assertSame(50, $query->getBindParams()['__qbL']);
    }

    public function testWhereNotEnoughParams(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Not enough bind parameters');

        Query::select('id')->from('users')->where('a = ? AND b = ?', [1]);
    }

    // ── Phase 2: HAVING ──

    public function testHaving(): void
    {
        $q = Query::select('status, COUNT(*) AS cnt')
            ->from('users')
            ->groupBy('status')
            ->having('COUNT(*) > ?', [5]);

        $sql = (string)$q;
        $bind = $q->getBindParams();

        $this->assertSame(
            'SELECT status, COUNT(*) AS cnt FROM users GROUP BY status HAVING COUNT(*) > :__qb0',
            $sql
        );
        $this->assertSame(['__qb0' => 5], $bind);
    }

    public function testHavingMultiple(): void
    {
        $q = Query::select('status, COUNT(*) AS cnt, AVG(age) AS avg_age')
            ->from('users')
            ->groupBy('status')
            ->having('COUNT(*) > ?', [5])
            ->having('AVG(age) < ?', [50]);

        $sql = (string)$q;
        $this->assertStringContainsString('HAVING COUNT(*) > :__qb0 AND AVG(age) < :__qb1', $sql);
        $this->assertSame(['__qb0' => 5, '__qb1' => 50], $q->getBindParams());
    }

    // ── Phase 2: Subquery ──

    public function testWhereWithSubquery(): void
    {
        $sub = Query::select('id')->from('users')->where('status = ?', ['active']);
        $main = Query::select('*')->from('orders')->where('user_id IN (?)', [$sub]);

        $sql = (string)$main;
        $bind = $main->getBindParams();

        $this->assertSame(
            'SELECT * FROM orders WHERE user_id IN (SELECT id FROM users WHERE status = :__qbs0___qb0)',
            $sql
        );
        $this->assertSame(['__qbs0___qb0' => 'active'], $bind);
    }

    public function testWhereWithSubqueryAndScalarParams(): void
    {
        $sub = Query::select('id')->from('users')->where('role = ?', ['admin']);
        $main = Query::select('*')
            ->from('orders')
            ->where('status = ?', ['pending'])
            ->where('user_id IN (?)', [$sub]);

        $sql = (string)$main;
        $bind = $main->getBindParams();

        $this->assertStringContainsString('status = :__qb0', $sql);
        $this->assertStringContainsString('user_id IN (SELECT id FROM users WHERE role = :__qbs0___qb0)', $sql);
        $this->assertSame([
            '__qb0' => 'pending',
            '__qbs0___qb0' => 'admin',
        ], $bind);
    }

    public function testNestedSubqueries(): void
    {
        $inner = Query::select('dept_id')->from('departments')->where('active = ?', [1]);
        $middle = Query::select('id')->from('users')->where('dept_id IN (?)', [$inner]);
        $outer = Query::select('*')->from('orders')->where('user_id IN (?)', [$middle]);

        $sql = (string)$outer;
        $bind = $outer->getBindParams();

        // Inner subquery bind should be doubly-prefixed for isolation
        $this->assertStringContainsString('SELECT * FROM orders WHERE user_id IN (SELECT id FROM users WHERE dept_id IN (SELECT dept_id FROM departments WHERE active = ', $sql);
        // All bind keys should be unique
        $this->assertCount(1, $bind);
        $this->assertSame(1, reset($bind));
    }

    // ── Phase 2: UNION ──

    public function testUnionBasic(): void
    {
        $q1 = Query::select('id, name')->from('active_users');
        $q2 = Query::select('id, name')->from('archived_users');

        $union = Query::union($q1, $q2);
        $sql = (string)$union;

        $this->assertSame('SELECT * FROM (SELECT id, name FROM active_users) AS __u0 UNION SELECT * FROM (SELECT id, name FROM archived_users) AS __u1', $sql);
    }

    public function testUnionAll(): void
    {
        $q1 = Query::select('id')->from('t1');
        $q2 = Query::select('id')->from('t2');

        $union = Query::unionAll($q1, $q2);
        $sql = (string)$union;

        $this->assertSame('SELECT * FROM (SELECT id FROM t1) AS __u0 UNION ALL SELECT * FROM (SELECT id FROM t2) AS __u1', $sql);
    }

    public function testUnionWithOrderByLimit(): void
    {
        $q1 = Query::select('id, name')->from('active_users');
        $q2 = Query::select('id, name')->from('archived_users');

        $union = Query::union($q1, $q2)->orderBy('name')->limit(20)->offset(10);
        $sql = (string)$union;

        $this->assertStringContainsString('UNION', $sql);
        $this->assertStringContainsString('ORDER BY name', $sql);
        $this->assertStringContainsString('LIMIT :__qbL', $sql);
        $this->assertStringContainsString('OFFSET :__qbO', $sql);
        $this->assertSame(['__qbL' => 20, '__qbO' => 10], $union->getBindParams());
    }

    public function testUnionBindKeyIsolation(): void
    {
        $q1 = Query::select('id, name')->from('active_users')->where('score > ?', [100]);
        $q2 = Query::select('id, name')->from('archived_users')->where('score > ?', [50]);

        $union = Query::union($q1, $q2);
        $bind = $union->getBindParams();

        // Each part gets its own prefix so keys don't collide
        $this->assertArrayHasKey('__qbu0___qb0', $bind);
        $this->assertArrayHasKey('__qbu1___qb0', $bind);
        $this->assertSame(100, $bind['__qbu0___qb0']);
        $this->assertSame(50, $bind['__qbu1___qb0']);
    }

    public function testUnionRequiresAtLeastTwo(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('UNION requires at least 2 queries');

        $q1 = Query::select('id')->from('users');
        Query::union($q1);
    }

    public function testUnionFetchAll(): void
    {
        $q1 = Query::select('id')->from('t1');
        $q2 = Query::select('id')->from('t2');
        $union = Query::union($q1, $q2);

        $client = $this->createMock(Client::class);
        $client->expects($this->once())
            ->method('select')
            ->with(
                'SELECT * FROM (SELECT id FROM t1) AS __u0 UNION SELECT * FROM (SELECT id FROM t2) AS __u1',
                null
            )
            ->willReturn([['id' => 1], ['id' => 2]]);

        $rows = $union->fetchAll($client);
        $this->assertSame([['id' => 1], ['id' => 2]], $rows);
    }

    public function testUnionRejectsWhere(): void
    {
        $q1 = Query::select('id')->from('t1');
        $q2 = Query::select('id')->from('t2');
        $union = Query::union($q1, $q2);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot use where() in union mode');

        $union->where('id > ?', [1]);
    }

    // ── Phase 2: Raw Expression ──

    public function testRawExpressionFactory(): void
    {
        $expr = Query::raw('SELECT 1');
        $this->assertInstanceOf(BindableQuery::class, $expr);
        $this->assertSame('SELECT 1', (string)$expr);
        $this->assertSame([], $expr->getBindParams());
    }

    public function testRawExpressionWithParams(): void
    {
        $expr = Query::raw('SELECT * FROM users WHERE status = ? AND age > ?', ['active', 18]);
        $this->assertSame('SELECT * FROM users WHERE status = :__qbr0 AND age > :__qbr1', (string)$expr);
        $this->assertSame(['__qbr0' => 'active', '__qbr1' => 18], $expr->getBindParams());
    }

    public function testRawAsSubquery(): void
    {
        $raw = Query::raw('SELECT id FROM vip_users WHERE level > ?', [5]);
        $main = Query::select('*')->from('orders')->where('user_id IN (?)', [$raw]);

        $sql = (string)$main;
        $bind = $main->getBindParams();

        $this->assertStringContainsString('user_id IN (SELECT id FROM vip_users WHERE level > :__qbs0___qbr0)', $sql);
        $this->assertSame(['__qbs0___qbr0' => 5], $bind);
    }
}
