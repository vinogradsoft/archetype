<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\SqlHelper;
use PHPUnit\Framework\TestCase;

final class SqlHelperRawHelpersTest extends TestCase
{
    public function testIdentifierListFromArray(): void
    {
        $out = SqlHelper::identifierList(['id', 'email']);
        $this->assertSame('id, email', $out);
    }

    public function testOrderByAlias(): void
    {
        $out = SqlHelper::orderBy(['created_at DESC', 'id']);
        $this->assertSame('created_at DESC, id', $out);
    }

    public function testIdentifierFromAllowlist(): void
    {
        $out = SqlHelper::identifierFromAllowlist(
            'newest',
            ['id' => 'id', 'newest' => 'created_at DESC'],
            'orderBy'
        );

        $this->assertSame('created_at DESC', $out);
    }

    public function testIdentifierListFromAllowlist(): void
    {
        $out = SqlHelper::identifierListFromAllowlist(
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
            SqlHelper::identifierFromAllowlist(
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

        SqlHelper::identifierFromAllowlist(
            'danger',
            ['danger' => 'id; DROP TABLE users'],
            'orderBy'
        );
    }

    public function testIdentifierListFromAllowlistRejectsEmptyKeyList(): void
    {
        $this->expectException(\RuntimeException::class);

        SqlHelper::identifierListFromAllowlist(
            [],
            ['id' => 'id'],
            'orderBy'
        );
    }

    public function testIdentifierFromAllowlistRejectsNonStringableFragment(): void
    {
        $this->expectException(\RuntimeException::class);

        SqlHelper::identifierFromAllowlist(
            'id',
            ['id' => ['bad']],
            'orderBy'
        );
    }

    public function testIdentifierRejectsInvalid(): void
    {
        $this->expectException(\RuntimeException::class);
        SqlHelper::identifier('id; drop table users');
    }

    public function testAppendWhereClauseWithoutWhere(): void
    {
        $sql = SqlHelper::appendWhereClause('SELECT id FROM users ORDER BY id', 'deleted_at IS NULL');
        $this->assertSame('SELECT id FROM users WHERE deleted_at IS NULL ORDER BY id', $sql);
    }

    public function testAppendWhereClauseWithWhere(): void
    {
        $sql = SqlHelper::appendWhereClause('SELECT id FROM users WHERE active = 1', 'deleted_at IS NULL');
        $this->assertSame('SELECT id FROM users WHERE active = 1 AND deleted_at IS NULL', $sql);
    }

    public function testAppendWhereClauseIgnoresWhereInSubquery(): void
    {
        $sql = SqlHelper::appendWhereClause(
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
        $sql = SqlHelper::appendWhereClause(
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
        $sql = SqlHelper::appendWhereClause(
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
        $sql = SqlHelper::appendWhereClause(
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

        SqlHelper::appendWhereClause(
            'SELECT id FROM a UNION ALL SELECT id FROM b ORDER BY id',
            'deleted_at IS NULL'
        );
    }

    public function testAppendWhereClauseRejectsTopLevelIntersect(): void
    {
        $this->expectException(\RuntimeException::class);

        SqlHelper::appendWhereClause(
            'SELECT id FROM a INTERSECT SELECT id FROM b',
            'deleted_at IS NULL'
        );
    }

    public function testAppendWhereClauseAllowsSetOperatorInsideSubquery(): void
    {
        $sql = SqlHelper::appendWhereClause(
            'SELECT * FROM (SELECT id FROM a UNION ALL SELECT id FROM b) t ORDER BY t.id',
            't.id > 0'
        );

        $this->assertSame(
            'SELECT * FROM (SELECT id FROM a UNION ALL SELECT id FROM b) t WHERE t.id > 0 ORDER BY t.id',
            $sql
        );
    }

    public function testAppendOrderByClausesIgnoresOrderByInSubquery(): void
    {
        $sql = SqlHelper::appendOrderByClauses(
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
        $sql = SqlHelper::appendOrderByClauses(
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
        $sql = SqlHelper::appendLimitClause(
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
        $sql = SqlHelper::appendLimitClause(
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
        $sql = SqlHelper::appendOffsetClause(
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
        $sql = SqlHelper::appendOffsetClause(
            'SELECT * FROM (SELECT id FROM users OFFSET 3) t',
            7
        );

        $this->assertSame(
            'SELECT * FROM (SELECT id FROM users OFFSET 3) t OFFSET 7',
            $sql
        );
    }

    public function testAppendSetAssignment(): void
    {
        $sql = SqlHelper::appendSetAssignment(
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
        $sql = SqlHelper::appendSetAssignment(
            'UPDATE users SET email = :email /* where marker */ WHERE id = :id',
            'updated_at = CURRENT_TIMESTAMP'
        );
        $this->assertSame(
            'UPDATE users SET email = :email /* where marker */, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
            $sql
        );
    }

    public function testAppendInsertColumnValue(): void
    {
        $sql = SqlHelper::appendInsertColumnValue(
            'INSERT INTO users (id, email) VALUES (:id, :email)',
            'created_at',
            'CURRENT_TIMESTAMP'
        );
        $this->assertSame(
            'INSERT INTO users (id, email, created_at) VALUES (:id, :email, CURRENT_TIMESTAMP)',
            $sql
        );
    }

    public function testAppendInsertColumnValueSkipsKeywordAndParensInsideComments(): void
    {
        $sql = SqlHelper::appendInsertColumnValue(
            'INSERT INTO users (id, email) /* values(x) marker */ VALUES (:id, :email)',
            'created_at',
            'CURRENT_TIMESTAMP'
        );
        $this->assertSame(
            'INSERT INTO users (id, email, created_at) /* values(x) marker */ VALUES (:id, :email, CURRENT_TIMESTAMP)',
            $sql
        );
    }

    public function testReplaceParamKeysPrefersFullDottedToken(): void
    {
        $sql = SqlHelper::replaceParamKeys(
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
        $sql = SqlHelper::replaceParamKeys(
            'SELECT * FROM users WHERE email = :item.id',
            ['item' => 'item_1']
        );

        $this->assertSame('SELECT * FROM users WHERE email = :item.id', $sql);
    }

    public function testReplaceParamKeysSkipsLiteralsCommentsAndPgCasts(): void
    {
        $sql = SqlHelper::replaceParamKeys(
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
        $sql = SqlHelper::replaceParamKeys(
            "SELECT \$\$ :item.id \$\$ AS a, \$tag\$ :item.id \$tag\$ AS b, :item.id AS c",
            ['item.id' => 'item__id']
        );

        $this->assertSame(
            "SELECT \$\$ :item.id \$\$ AS a, \$tag\$ :item.id \$tag\$ AS b, :item__id AS c",
            $sql
        );
    }

    public function testUniquifyNamedPlaceholdersRewritesDuplicates(): void
    {
        $result = SqlHelper::uniquifyNamedPlaceholders(
            'SELECT * FROM a WHERE id = :id UNION ALL SELECT * FROM b WHERE id = :id',
            ['id' => 10]
        );

        $this->assertSame(
            'SELECT * FROM a WHERE id = :id UNION ALL SELECT * FROM b WHERE id = :id__dup2',
            $result['sql']
        );
        $this->assertSame(
            ['id' => 10, 'id__dup2' => 10],
            $result['bind']
        );
    }

    public function testUniquifyNamedPlaceholdersSkipsQuotedLiterals(): void
    {
        $result = SqlHelper::uniquifyNamedPlaceholders(
            "SELECT ':id' AS lit, id FROM users WHERE id = :id",
            ['id' => 10]
        );

        $this->assertSame(
            "SELECT ':id' AS lit, id FROM users WHERE id = :id",
            $result['sql']
        );
        $this->assertSame(['id' => 10], $result['bind']);
    }

    public function testUniquifyNamedPlaceholdersSkipsPostgresDollarQuotedStrings(): void
    {
        $result = SqlHelper::uniquifyNamedPlaceholders(
            'SELECT $$:id$$ AS lit, $tag$:id$tag$ AS lit2, id FROM users WHERE id = :id OR id = :id',
            ['id' => 10]
        );

        $this->assertSame(
            'SELECT $$:id$$ AS lit, $tag$:id$tag$ AS lit2, id FROM users WHERE id = :id OR id = :id__dup2',
            $result['sql']
        );
        $this->assertSame(
            ['id' => 10, 'id__dup2' => 10],
            $result['bind']
        );
    }
}
