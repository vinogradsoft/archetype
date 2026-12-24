<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Sql\SqlBoundSelect;
use PHPUnit\Framework\TestCase;

final class SqlBoundSelectTest extends TestCase
{
    public function testACollectionCanVerifyItsProjectionIndependentlyOfItsFilter(): void
    {
        $sql = 'SELECT id, display AS label FROM records WHERE group_id = :owner AND display IS NOT NULL';
        self::assertNull(SqlBoundSelect::parse($sql));
        $read = SqlBoundSelect::parse($sql, allowOtherFilters: true);
        self::assertSame(['id' => 'id', 'label' => 'display'], $read->columns);
        self::assertSame([], $read->predicates);
        self::assertNull(SqlBoundSelect::parse($sql . ' UNION SELECT 1, 2', allowOtherFilters: true));
    }

    public function testCapturesTheOriginalSpellingAndIgnoresOrdinaryComments(): void
    {
        $read = SqlBoundSelect::parse(<<<'SQL'
            select e.id AS eventId, e.kind, body /* FROM fake */
              FROM app.Events as e
             where e.kind = :type and id /* AND body = :ignored */ = :eventId;
            SQL);
        self::assertSame('app.Events', $read->table);
        self::assertSame(['eventId' => 'id', 'kind' => 'kind', 'body' => 'body'], $read->columns);
        self::assertSame(['kind' => 'type', 'id' => 'eventId'], $read->predicates);
        foreach (['*', 'e.*'] as $columns) {
            $star = SqlBoundSelect::parse("SELECT {$columns} FROM Events e WHERE e.id=:id");
            self::assertNotNull($star);
            self::assertNull($star->columns);
        }
    }

    public function testAOneColumnProjectionIsNotAStar(): void
    {
        $read = SqlBoundSelect::parse('select post_id as ownerId from Comments where id = :wanted');
        self::assertSame('Comments', $read->table);
        self::assertSame(['ownerId' => 'post_id'], $read->columns);
        self::assertSame(['id' => 'wanted'], $read->predicates);
        self::assertSame(['id' => 'id'], SqlBoundSelect::parse('select id from x where id = :id')->columns);
    }

    public function testAQualifiedColumnCanHaveTheSameNameAsASqlValue(): void
    {
        $read = SqlBoundSelect::parse('SELECT x.id, x.current_user AS author FROM x WHERE x.id = :wanted');
        self::assertSame(['id' => 'id', 'author' => 'current_user'], $read->columns);
    }

    public static function invalid(): iterable
    {
        foreach ([
            'DELETE id FROM x WHERE id = :id',
            'SELECT FROM x WHERE id = :id',
            'SELECT id FROM :table WHERE id = :id',
            'SELECT id FROM app.:table WHERE id = :id',
            'SELECT id FROM x AS :alias WHERE id = :id',
            'SELECT id FROM x a OR id = :id',
            'SELECT id, * FROM x WHERE id = :id',
            'SELECT id AS A, name AS a FROM x WHERE id = :id',
            'SELECT :id AS id',
            'SELECT :id AS id FROM x WHERE id = :id',
            'SELECT 1 AS id FROM x WHERE id = :id',
            'SELECT id, NULL AS body FROM x WHERE id = :id',
            'SELECT id, false AS active FROM x WHERE id = :id',
            'SELECT id, CURRENT_TIMESTAMP AS updated_at FROM x WHERE id = :id',
            'SELECT id, current_user AS author FROM x WHERE id = :id',
            'SELECT x.active FROM x WHERE TRUE = :id',
            'SELECT id AS a, b AS A FROM x WHERE id = :id',
            'SELECT *, x.id FROM x WHERE id = :id',
            'SELECT id, FROM x WHERE id = :id',
            'SELECT y.id FROM x WHERE id = :id',
            'SELECT id FROM x WHERE y.id = :id',
            'SELECT id FROM x WHERE id = :id AND ID = :other',
            'SELECT id FROM x WHERE id = :id AND',
            "SELECT id FROM x WHERE id = ':id'",
            'SELECT id FROM x WHERE id = :id /*',
            'SELECT id FROM x WHERE id = :id /*! OR 1 */',
            'SELECT id FROM x WHERE id = :id /* /* */ */',
            'SELECT id FROM x WHERE id = :id UNION SELECT id FROM x',
            'SELECT id FROM x WHERE id = :id; SELECT * FROM x',
            'SELECT id FROM x WHERE id = :id;;',
            'SELECT id FROM x WHERE id = :id OR owner_id = :ownerId',
            'SELECT id FROM x WHERE id = :id::integer',
            'SELECT id FROM x WHERE id = :id LIMIT 1',
            'SELECT id FROM x WHERE id = :id --1 OR 1',
        ] as $sql) {
            yield $sql => [$sql];
        }
    }

    /** @dataProvider invalid */
    public function testNeverAcceptsAPartialProof(string $sql): void
    {
        self::assertNull(SqlBoundSelect::parse($sql));
    }
}
