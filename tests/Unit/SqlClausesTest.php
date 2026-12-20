<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\SqlBoundaries;
use Archetype\Codegen\Runtime\SqlClauses;
use Archetype\Codegen\Runtime\SqlFragments;
use Archetype\Codegen\Runtime\SqlIdentifiers;
use Archetype\Codegen\Runtime\SqlParameters;
use PHPUnit\Framework\TestCase;

final class SqlClausesTest extends TestCase
{
    public function testOffsetAsANameAndAsAPageBoundary(): void
    {
        foreach (['s.offset', 's .offset', "s.\t/* метка */\noffset", 'offset', 'id, offset',
            'DISTINCT offset', 'id AS offset', 'id + offset', 'CASE WHEN offset > 1 THEN offset END',
            's.window, s.limit, s.returning, s.union', ':scope.union, :value::int, :limit',
            'признакwhere', 'ценаoffset + 1', 's.товарlimit', 'limitДней', 'id$offset + 1',
        ] as $column) {
            $sql = "SeLeCT {$column} FROM samples s";
            self::assertNull(SqlBoundaries::clausePositions($sql, 'sqlite')['offset'], $sql);
            SqlClauses::assertKeysetSource($sql, 'sqlite');
            self::assertSame($sql . ' WHERE tenant_id = :tenant', SqlClauses::appendWhereClause($sql, 'tenant_id = :tenant', 'sqlite'));
        }
        foreach (['SELECT 1', 'SELECT :n', "SELECT 'строка'", 'SELECT * FROM (SELECT id FROM t LIMIT 1 OFFSET 0) s',
            'SELECT s.offset FROM samples s ORDER /* note */ BY s.offset',
        ] as $head) {
            $sql = $head . ' LIMIT 1 OFFSET 0';
            $pos = SqlBoundaries::clausePositions($sql);
            self::assertSame(strrpos($sql, 'LIMIT'), $pos['limit']);
            self::assertSame(strrpos($sql, 'OFFSET'), $pos['offset']);
        }
        $sql = 'SELECT id FROM samples WHERE offset > 3 OR id = offset';
        self::assertSame('SELECT id FROM samples WHERE (offset > 3 OR id = offset) AND tenant_id = :tenant',
            SqlClauses::appendWhereClause($sql, 'tenant_id = :tenant', 'sqlite'));
        $sql = 'SELECT 1 LIMIT ALL OFFSET 2';
        self::assertSame(strpos($sql, 'OFFSET'), SqlBoundaries::clausePositions($sql, 'standard')['offset']);
    }

    public function testQualifiedNamesDoNotChangeTheOrderOfOperations(): void
    {
        $head = 'WITH sample AS (SELECT 1) SELECT s.offset FROM sample s';
        $sql = $head . ' ORDER BY s.offset FOR NO KEY UPDATE';
        $sql = SqlClauses::appendOrderByClauses($sql, ['s.limit']);
        $sql = SqlClauses::appendOffsetClause(SqlClauses::appendLimitClause($sql, 3), 1);
        self::assertSame($head . ' WHERE active ORDER BY s.offset, s.limit LIMIT 3 OFFSET 1 FOR NO KEY UPDATE',
            SqlClauses::appendWhereClause($sql, 'active'));
        $update = 'UPDATE samples SET offset = src.offset, v = src.returning';
        $tail = ' FROM src WHERE samples.id = src.id RETURNING samples.offset';
        self::assertSame($update . ', actor = :actor' . $tail, SqlClauses::appendSetAssignment($update . $tail, 'actor = :actor'));
        $insert = 'INSERT INTO samples (id) SELECT s.returning FROM src s';
        self::assertFalse(SqlClauses::hasTopLevelReturning($insert));
        self::assertSame($insert . ' ON CONFLICT DO NOTHING RETURNING id',
            SqlClauses::appendConflictClause($insert . ' RETURNING id', 'ON CONFLICT DO NOTHING'));
    }

    public function testEachPredicateRemainsAUnitWhenAddingFilters(): void
    {
        $sql = SqlClauses::appendWhereClause(
            'SELECT id FROM posts WHERE id = :id or featured = 1 ORDER BY id LIMIT 5 FOR UPDATE',
            'visible = 1 OR owner_id = :owner',
        );
        self::assertSame(
            'SELECT id FROM posts WHERE (id = :id or featured = 1) AND (visible = 1 OR owner_id = :owner) AND archived = 0 ORDER BY id LIMIT 5 FOR UPDATE',
            SqlClauses::appendWhereClause($sql, 'archived = 0'),
        );
        self::assertSame(
            'DELETE FROM posts WHERE (draft || hidden) AND (assigned XOR closed) RETURNING id',
            SqlClauses::appendWhereClause('DELETE FROM posts WHERE draft || hidden RETURNING id', 'assigned XOR closed'),
        );
    }

    public function testOnlyAnOuterDisjunctionNeedsGrouping(): void
    {
        $sql = "SELECT 'OR' FROM posts WHERE (open OR archived) AND id IN (SELECT id FROM users WHERE a OR b)";
        $filter = "status = 'OR' /* OR */ AND owner = :or";
        self::assertSame($sql . ' AND ' . $filter, SqlClauses::appendWhereClause($sql, $filter));
        self::assertSame(
            "SELECT id FROM posts WHERE (a OR b -- chosen\n)\nAND visible = 1 ORDER BY id",
            SqlClauses::appendWhereClause("SELECT id FROM posts WHERE a OR b -- chosen\nORDER BY id", 'visible = 1'),
        );
    }

    public function testTrimOverridesMatchTokensOnEitherEdge(): void
    {
        $where = static fn(string $sql): string => SqlFragments::applyTrim($sql, 'WHERE', null, ['AND', 'OR'], ['AND', 'OR']);
        self::assertSame('WHERE id = 1', $where(' and  id = 1 Or '));
        self::assertSame('WHERE (id = 1)', $where('or(id = 1)'));
        self::assertSame('WHERE ordered = brand', $where('ordered = brand'));
        self::assertSame('WHERE id = :or', $where('id = :or'));
        self::assertSame('', $where('AND'));
        self::assertSame('SET a = :a', SqlFragments::applyTrim(' ,a = :a, ', 'SET', null, [','], [',']));
    }

    public function testClauseCompositionKeepsCommentsLiteralsAndHintsIntact(): void
    {
        $body = <<<'SQL'
SELECT /*+ hint */ 'a; b', $$word;$$ FROM users
SQL;
        self::assertSame(
            $body . "  /* ; */ -- tail;\nWHERE active = 1",
            SqlClauses::appendWhereClause($body . '; /* ; */ -- tail;', 'active = 1')
        );
        self::assertSame("WHERE /* one */ label = '/* text */' /* two */", SqlFragments::applyWhere("/* one */ AND label = '/* text */' /* two */"));
        self::assertSame('/*! SQL_NO_CACHE */', SqlFragments::normalizeSql('/*! SQL_NO_CACHE */'));
        self::assertSame('/*M! SQL_NO_CACHE */', SqlFragments::normalizeSql('/*M! SQL_NO_CACHE */'));
        self::assertSame("SELECT id FROM t #> note\nWHERE active",
            SqlClauses::appendWhereClause('SELECT id FROM t #> note', 'active', 'mysql'));
        self::assertSame("WHERE # note\nactive", SqlFragments::applyWhere("# note\nAND active", 'mysql'));
    }

    public function testARequiredFilterNeedsAnOuterStatement(): void
    {
        $this->expectExceptionMessage('Cannot locate WHERE');
        SqlClauses::appendWhereClause('WITH q AS (SELECT id FROM t) TABLE q', 'active');
    }

    public function testClausesCannotAccidentallyApplyToASecondStatement(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('single statement');
        SqlClauses::appendLimitClause('SELECT id FROM users; SELECT id FROM notes', 1);
    }

    public function testStatementGuardAlsoCoversTheTailAfterTheInsertionPoint(): void
    {
        $this->expectExceptionMessage('single statement');
        SqlClauses::appendWhereClause('SELECT id FROM users ORDER BY id; SELECT id FROM notes', 'enabled');
    }

    public function testInsertPolicyCannotApplyToJustTheFirstStatement(): void
    {
        $this->expectExceptionMessage('single statement');
        SqlClauses::applyInsertPolicy('INSERT INTO t (v) VALUES (1); INSERT INTO t (v) VALUES (2)', ['actor' => ':id']);
    }

    public function testAuditAssignmentRequiresAnOuterSet(): void
    {
        $this->expectExceptionMessage('SET');
        SqlClauses::appendSetAssignment('UPDATE posts WHERE id = :id', 'actor = :actor');
    }

    public function testConflictClauseCannotEndUpInsideATrailingComment(): void
    {
        $sql = 'INSERT INTO t (id) VALUES (:id) -- note';
        self::assertSame($sql . "\nON CONFLICT DO NOTHING", SqlClauses::appendConflictClause($sql, 'ON CONFLICT DO NOTHING'));
    }

    public function testOrderByAcceptsStringableClausesAndRejectsOtherObjects(): void
    {
        $order = new class implements \Stringable {
            public function __toString(): string
            {
                return 'name DESC';
            }
        };
        self::assertSame(
            'SELECT name FROM users ORDER BY name DESC',
            SqlClauses::appendOrderByClauses('SELECT name FROM users', [$order])
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ORDER BY clause at index 1 must be stringable');
        SqlClauses::appendOrderByClauses('SELECT name FROM users', [$order, new \stdClass()]);
    }

    public function testIdentifierListFromArray(): void
    {
        $out = SqlIdentifiers::identifierList(['id', 'email']);
        $this->assertSame('id, email', $out);
    }

    public function testOrderByAlias(): void
    {
        $out = SqlIdentifiers::orderBy(['created_at DESC', 'id']);
        $this->assertSame('created_at DESC, id', $out);
    }

    public function testIdentifierFromAllowlist(): void
    {
        $out = SqlIdentifiers::identifierFromAllowlist(
            'newest',
            ['id' => 'id', 'newest' => 'created_at DESC'],
            'orderBy'
        );

        $this->assertSame('created_at DESC', $out);
    }

    public function testIdentifierListFromAllowlist(): void
    {
        $out = SqlIdentifiers::identifierListFromAllowlist(
            ['newest', 'id'],
            ['id' => 'id', 'newest' => 'created_at DESC'],
            'orderBy'
        );

        $this->assertSame('created_at DESC, id', $out);
    }

    public function testIdentifierFromAllowlistRejectsUnknownKeyWithoutLeakingPayload(): void
    {
        $payload = "newest\nX-Injected: yes";

        try {
            SqlIdentifiers::identifierFromAllowlist(
                $payload,
                ['id' => 'id', 'newest' => 'created_at DESC'],
                'orderBy'
            );
            self::fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('Unknown orderBy allowlist key', $message);
            $this->assertStringContainsString('(len=', $message);
            $this->assertStringNotContainsString('X-Injected', $message);
        }
    }

    public function testIdentifierFromAllowlistRejectsUnsafeAllowlistFragment(): void
    {
        $this->expectException(\RuntimeException::class);

        SqlIdentifiers::identifierFromAllowlist(
            'danger',
            ['danger' => 'id; DROP TABLE users'],
            'orderBy'
        );
    }

    public function testIdentifierListFromAllowlistRejectsEmptyKeyList(): void
    {
        $this->expectException(\RuntimeException::class);

        SqlIdentifiers::identifierListFromAllowlist(
            [],
            ['id' => 'id'],
            'orderBy'
        );
    }

    public function testIdentifierFromAllowlistRejectsNonStringableFragment(): void
    {
        $this->expectException(\RuntimeException::class);

        SqlIdentifiers::identifierFromAllowlist(
            'id',
            ['id' => ['bad']],
            'orderBy'
        );
    }

    public function testIdentifierRejectsInvalid(): void
    {
        $this->expectException(\RuntimeException::class);
        SqlIdentifiers::identifier('id; drop table users');
    }

    public function testAppendWhereClauseWithoutWhere(): void
    {
        $sql = SqlClauses::appendWhereClause('SELECT id FROM users ORDER BY id', 'deleted_at IS NULL');
        $this->assertSame('SELECT id FROM users WHERE deleted_at IS NULL ORDER BY id', $sql);
    }

    public function testAppendWhereClauseWithWhere(): void
    {
        $sql = SqlClauses::appendWhereClause('SELECT id FROM users WHERE active = 1', 'deleted_at IS NULL');
        $this->assertSame('SELECT id FROM users WHERE active = 1 AND deleted_at IS NULL', $sql);
    }

    public function testAppendWhereClauseIgnoresWhereInSubquery(): void
    {
        $sql = SqlClauses::appendWhereClause(
            'SELECT * FROM (SELECT id FROM users WHERE active = 1 ORDER BY id) t ORDER BY t.id',
            'deleted_at IS NULL'
        );
        $this->assertSame(
            'SELECT * FROM (SELECT id FROM users WHERE active = 1 ORDER BY id) t WHERE deleted_at IS NULL ORDER BY t.id',
            $sql
        );
    }

    public function testAppendWhereClauseIgnoresOrderByInsideStringLiteral(): void
    {
        $sql = SqlClauses::appendWhereClause(
            "SELECT 'ORDER BY' AS marker, id FROM users ORDER BY id",
            'deleted_at IS NULL'
        );
        $this->assertSame(
            "SELECT 'ORDER BY' AS marker, id FROM users WHERE deleted_at IS NULL ORDER BY id",
            $sql
        );
    }

    public function testAppendWhereClauseIgnoresOrderByInsideBlockComment(): void
    {
        $sql = SqlClauses::appendWhereClause(
            'SELECT id FROM users /* ORDER BY id */ ORDER BY id',
            'deleted_at IS NULL'
        );
        $this->assertSame(
            'SELECT id FROM users /* ORDER BY id */ WHERE deleted_at IS NULL ORDER BY id',
            $sql
        );
    }

    public function testAppendWhereClauseSplitsAtHaving(): void
    {
        $sql = SqlClauses::appendWhereClause(
            'SELECT id, count(*) c FROM users GROUP BY id HAVING count(*) > 1 ORDER BY id',
            'deleted_at IS NULL'
        );
        $this->assertSame(
            'SELECT id, count(*) c FROM users WHERE deleted_at IS NULL GROUP BY id HAVING count(*) > 1 ORDER BY id',
            $sql
        );
    }

    public function testAppendWhereClauseRejectsTopLevelUnion(): void
    {
        $this->expectException(\RuntimeException::class);

        SqlClauses::appendWhereClause(
            'SELECT id FROM a UNION ALL SELECT id FROM b ORDER BY id',
            'deleted_at IS NULL'
        );
    }

    public function testAppendWhereClauseRejectsTopLevelIntersect(): void
    {
        $this->expectException(\RuntimeException::class);

        SqlClauses::appendWhereClause(
            'SELECT id FROM a INTERSECT SELECT id FROM b',
            'deleted_at IS NULL'
        );
    }

    public function testAppendWhereClauseAllowsSetOperatorInsideSubquery(): void
    {
        $sql = SqlClauses::appendWhereClause(
            'SELECT * FROM (SELECT id FROM a UNION ALL SELECT id FROM b) t ORDER BY t.id',
            't.id > 0'
        );

        $this->assertSame(
            'SELECT * FROM (SELECT id FROM a UNION ALL SELECT id FROM b) t WHERE t.id > 0 ORDER BY t.id',
            $sql
        );
    }

    public static function rowLocks(): iterable
    {
        yield ['FOR UPDATE'];
        yield ['FOR SHARE NOWAIT'];
        yield ['FOR NO KEY UPDATE'];
        yield ['FOR KEY SHARE OF u'];
        yield ['LOCK IN SHARE MODE SKIP LOCKED'];
        yield ['FOR /* owner */ NO KEY UPDATE'];
        yield ['lock /* read */ in share mode'];
    }

    /** @dataProvider rowLocks */
    public function testFilterAndPagingPrecedeTheSameRowLock(string $lock): void
    {
        $sql = "SELECT u.id FROM users u WHERE u.id = :id {$lock}";
        self::assertTrue(SqlClauses::hasTopLevelRowLock($sql));
        $sql = SqlClauses::appendWhereClause($sql, 'active = 1');
        $sql = SqlClauses::appendOrderByClauses($sql, ['u.id']);
        $sql = SqlClauses::appendLimitClause($sql, 5);
        $sql = SqlClauses::appendOffsetClause($sql, 2);
        self::assertSame(
            "SELECT u.id FROM users u WHERE u.id = :id AND active = 1 ORDER BY u.id LIMIT 5 OFFSET 2 {$lock}",
            $sql
        );
    }

    public function testParameterNamesAreNotKeywords(): void
    {
        $sql = 'SELECT :where AS x, :limit AS y FROM users WHERE id = :offset FOR UPDATE';
        $sql = SqlClauses::appendWhereClause($sql, 'active = 1');
        $sql = SqlClauses::appendLimitClause($sql, 3);
        self::assertSame('SELECT :where AS x, :limit AS y FROM users WHERE id = :offset AND active = 1 LIMIT 3 FOR UPDATE', $sql);
    }

    public function testOuterFilterPrecedesAQuotedWindowAndIgnoresAnInnerWindow(): void
    {
        $head = 'SELECT id, row_number() OVER "sort" FROM (SELECT id FROM users WINDOW w AS (ORDER BY id)) u';
        $tail = ' WINDOW /* hint */ "sort" AS (ORDER BY id) ORDER BY id';
        self::assertSame($head . ' WHERE id > 1' . $tail, SqlClauses::appendWhereClause($head . $tail, 'id > 1'));
        self::assertSame('SELECT window FROM t WHERE id > 1', SqlClauses::appendWhereClause('SELECT window FROM t', 'id > 1'));
    }

    public function testExplicitFetchAndCommaLimitKeepTheirRowBounds(): void
    {
        $sql = 'SELECT id FROM users ORDER BY id FETCH FIRST 5 ROWS ONLY';
        self::assertSame($sql, SqlClauses::appendLimitClause($sql, 3));
        self::assertSame(
            'SELECT id FROM users ORDER BY id OFFSET 2 FETCH FIRST 5 ROWS ONLY',
            SqlClauses::appendOffsetClause($sql, 2)
        );
        $sql = 'SELECT id FROM users ORDER BY id LIMIT :skip, :take';
        self::assertSame($sql, SqlClauses::appendOffsetClause($sql, 2));
        $sql = "SELECT id FROM users LIMIT COALESCE(:size, 5) /* , */";
        self::assertSame($sql . ' OFFSET 2', SqlClauses::appendOffsetClause($sql, 2));
    }

    public function testAppendOrderByClausesIgnoresOrderByInSubquery(): void
    {
        $sql = SqlClauses::appendOrderByClauses(
            'SELECT * FROM (SELECT id FROM users ORDER BY id) t',
            ['t.id DESC']
        );

        $this->assertSame(
            'SELECT * FROM (SELECT id FROM users ORDER BY id) t ORDER BY t.id DESC',
            $sql
        );
    }

    public function testAppendOrderByClausesAppendsBeforeTopLevelLimit(): void
    {
        $sql = SqlClauses::appendOrderByClauses(
            'SELECT id FROM users ORDER BY id LIMIT 10',
            ['created_at DESC']
        );

        $this->assertSame(
            'SELECT id FROM users ORDER BY id, created_at DESC LIMIT 10',
            $sql
        );
    }

    public function testAppendLimitClauseIgnoresLimitInSubquery(): void
    {
        $sql = SqlClauses::appendLimitClause(
            'SELECT * FROM (SELECT id FROM users LIMIT 5) t',
            10
        );

        $this->assertSame(
            'SELECT * FROM (SELECT id FROM users LIMIT 5) t LIMIT 10',
            $sql
        );
    }

    public function testAppendLimitClauseInsertsBeforeTopLevelOffset(): void
    {
        $sql = SqlClauses::appendLimitClause(
            'SELECT id FROM users ORDER BY id OFFSET 20',
            10
        );

        $this->assertSame(
            'SELECT id FROM users ORDER BY id LIMIT 10 OFFSET 20',
            $sql
        );
    }

    public function testAppendOffsetClauseInsertsBeforeForUpdate(): void
    {
        $sql = SqlClauses::appendOffsetClause(
            'SELECT id FROM users ORDER BY id LIMIT 10 FOR UPDATE',
            5
        );

        $this->assertSame(
            'SELECT id FROM users ORDER BY id LIMIT 10 OFFSET 5 FOR UPDATE',
            $sql
        );
    }

    public function testAppendOffsetClauseIgnoresOffsetInSubquery(): void
    {
        $sql = SqlClauses::appendOffsetClause(
            'SELECT * FROM (SELECT id FROM users OFFSET 3) t',
            7
        );

        $this->assertSame(
            'SELECT * FROM (SELECT id FROM users OFFSET 3) t LIMIT ' . PHP_INT_MAX . ' OFFSET 7',
            $sql
        );
    }

    public function testAppendSetAssignment(): void
    {
        $sql = SqlClauses::appendSetAssignment(
            'UPDATE users SET email = :email WHERE id = :id',
            'updated_at = CURRENT_TIMESTAMP'
        );
        $this->assertSame(
            'UPDATE users SET email = :email, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            $sql
        );
    }

    public function testAppendSetAssignmentSkipsKeywordInCommentsAndKeepsRealWhereBoundary(): void
    {
        $sql = SqlClauses::appendSetAssignment(
            'UPDATE users SET email = :email /* where marker */ WHERE id = :id',
            'updated_at = CURRENT_TIMESTAMP'
        );
        $this->assertSame(
            'UPDATE users SET email = :email /* where marker */, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            $sql
        );
    }

    public function testUpdateAssignmentSkipsNamedParametersAndPrecedesFrom(): void
    {
        $sql = 'UPDATE queue SET total = :limit, changed = queued IS DISTINCT FROM :queued '
            . 'FROM stock WHERE stock.id = queue.id RETURNING queue.id';
        self::assertSame(
            'UPDATE queue SET total = :limit, changed = queued IS DISTINCT FROM :queued, updated_at = NOW() '
                . 'FROM stock WHERE stock.id = queue.id RETURNING queue.id',
            SqlClauses::appendSetAssignment($sql, 'updated_at = NOW()')
        );
        self::assertSame(
            'UPDATE queue SET total = :offset, touched = 1 WHERE id = :id',
            SqlClauses::appendSetAssignment('UPDATE queue SET total = :offset WHERE id = :id', 'touched = 1')
        );
    }

    public function testInsertColumnKeepsQuotedAndNestedParenthesesIntact(): void
    {
        $prefix = "WITH source AS (SELECT '(' AS x) INSERT INTO queue (id, label";
        $values = ") VALUES ((SELECT id FROM users WHERE id = :id FOR SHARE), CONCAT(:name, ')')";
        $sql = $prefix . $values . ') RETURNING id';
        self::assertSame(
            $prefix . ', created_at' . $values . ', NOW()) RETURNING id',
            SqlClauses::applyInsertPolicy($sql, ['created_at' => 'NOW()'])
        );
    }

    public function testInsertPolicyAppliesToEachTupleBeforeUpsertOrReturning(): void
    {
        $sql = "INSERT INTO queue (id, label) VALUES (1, CONCAT(')', :name)), /* ( */ (2, 'x,y'), (3, :name)";
        $expected = "INSERT INTO queue (id, label, actor) VALUES (1, CONCAT(')', :name), :actor), /* ( */ (2, 'x,y', :actor), (3, :name, :actor)";
        foreach (['', ' RETURNING (id + 1)', ' ON CONFLICT (id) DO NOTHING', ' ON DUPLICATE KEY UPDATE label = VALUES(label)'] as $tail) {
            self::assertSame($expected . $tail, SqlClauses::applyInsertPolicy($sql . $tail, ['actor' => ':actor']));
        }
    }

    public function testUnsupportedInsertCannotSilentlyDropPolicyColumns(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('INSERT INTO');
        SqlClauses::applyInsertPolicy('INSERT INTO queue (id) SELECT id FROM users', ['created_at' => 'NOW()']);
    }

    /** @dataProvider duplicateColumns */
    public function testInsertRejectsExplicitPolicyColumns(string $target): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("INSERT already specifies policy column 'tenant'");
        SqlClauses::applyInsertPolicy(
            "INSERT INTO posts (id, {$target}) VALUES (1, 2)",
            ['created_at' => 'CURRENT_TIMESTAMP', 'tenant' => ':tenantId'],
        );
    }

    public static function duplicateColumns(): iterable
    {
        yield ['tenant'];
        yield ['"tenant"'];
        yield ["'tenant'"];
        yield ['`TENANT`'];
        yield ['[Tenant]'];
        yield ['/* input */ tenant /* id */'];
    }

    public function testInsertPolicySkipsCommentsAndDistinctQuotedNames(): void
    {
        self::assertSame(
            'INSERT INTO users (id /* tenant */, "tenant,name", tenant) VALUES (1, 2, :owner)',
            SqlClauses::applyInsertPolicy('INSERT INTO users (id /* tenant */, "tenant,name") VALUES (1, 2)', ['tenant' => ':owner']),
        );
    }

    public function testApplyInsertPolicy(): void
    {
        $sql = SqlClauses::applyInsertPolicy(
            'INSERT INTO users (id, email) VALUES (:id, :email)',
            ['created_at' => 'CURRENT_TIMESTAMP']
        );
        $this->assertSame(
            'INSERT INTO users (id, email, created_at) VALUES (:id, :email, CURRENT_TIMESTAMP)',
            $sql
        );
    }

    public function testApplyInsertPolicySkipsKeywordAndParensInsideComments(): void
    {
        $sql = SqlClauses::applyInsertPolicy(
            'INSERT INTO users (id, email) /* values(x) marker */ VALUES (:id, :email)',
            ['created_at' => 'CURRENT_TIMESTAMP']
        );
        $this->assertSame(
            'INSERT INTO users (id, email, created_at) /* values(x) marker */ VALUES (:id, :email, CURRENT_TIMESTAMP)',
            $sql
        );
    }

    public function testReplaceParamKeysPrefersFullDottedToken(): void
    {
        $sql = SqlParameters::replaceParamKeys(
            'SELECT * FROM users WHERE owner = :item AND email = :item.id',
            [
                'item' => 'item_1',
                'item.id' => 'item__id',
            ]
        );

        $this->assertSame(
            'SELECT * FROM users WHERE owner = :item_1 AND email = :item__id',
            $sql
        );
    }

    public function testReplaceParamKeysDoesNotPartiallyRewriteDottedToken(): void
    {
        $sql = SqlParameters::replaceParamKeys(
            'SELECT * FROM users WHERE email = :item.id',
            ['item' => 'item_1']
        );

        $this->assertSame('SELECT * FROM users WHERE email = :item.id', $sql);
    }

    public function testReplaceParamKeysSkipsLiteralsCommentsAndPgCasts(): void
    {
        $sql = SqlParameters::replaceParamKeys(
            "SELECT ':item.id' AS lit, profile::text\n" .
            "FROM users -- :item.id\n" .
            "WHERE email = :item.id /* :item.id */ AND note = ':item.id'",
            [
                'item.id' => 'item__id',
                'text' => 'text_rewritten',
            ]
        );

        $this->assertSame(
            "SELECT ':item.id' AS lit, profile::text\n" .
            "FROM users -- :item.id\n" .
            "WHERE email = :item__id /* :item.id */ AND note = ':item.id'",
            $sql
        );
    }

    public function testReplaceParamKeysSkipsPostgresDollarQuotedStrings(): void
    {
        $sql = SqlParameters::replaceParamKeys(
            "SELECT \$\$ :item.id \$\$ AS a, \$tag\$ :item.id \$tag\$ AS b, :item.id AS c",
            ['item.id' => 'item__id']
        );

        $this->assertSame(
            "SELECT \$\$ :item.id \$\$ AS a, \$tag\$ :item.id \$tag\$ AS b, :item__id AS c",
            $sql
        );
    }

    public function testNamedPlaceholderPlanReservesNamesEvenIfTheyOccurLater(): void
    {
        $result = SqlParameters::planNamedPlaceholders(
            'SELECT :id, :id, :other, :id__dup2, :id, :other'
        );

        self::assertSame('SELECT :id, :id__dup3, :other, :id__dup2, :id__dup4, :other__dup2', $result['sql']);
        self::assertSame([
            'id' => ['id__dup3', 'id__dup4'],
            'other' => ['other__dup2'],
            'id__dup2' => [],
        ], $result['bindings']);
    }

    public function testNamedPlaceholderPlanIgnoresLiteralsCommentsAndCasts(): void
    {
        $sql = <<<'SQL'
SELECT ':id', ":id", `:id`, $$:id$$, $tag$:id$tag$, :id::id, /* :id */ 1 -- :id
# :id
SQL;
        self::assertSame(['sql' => $sql, 'bindings' => []], SqlParameters::planNamedPlaceholders($sql));
        $plan = SqlParameters::planNamedPlaceholders($sql . "\n, :id");
        self::assertSame($sql . "\n, :id__dup2", $plan['sql']);
        self::assertSame(['id' => ['id__dup2']], $plan['bindings']);
    }
}
