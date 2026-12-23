<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Query\BindableQuery;
use Archetype\Query\Query;
use Archetype\Query\QueryInterpolation;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;

final class SqlBindableQueryTest extends TestCase
{
    public function testACustomQuerySuppliesItsDialectAndItsOwnBinding(): void
    {
        $query = new class implements BindableQuery {
            public ?SqlDialect $dialect { get => SqlDialect::Sqlite; }

            public function __toString(): string
            {
                return "SELECT :n AS id --don't bind :unused";
            }

            public function getBindParams(): array
            {
                return [':n' => 9];
            }
        };
        $union = Query::unionAll(Query::raw('SELECT ? AS id', [4]), $query);
        self::assertSame(SqlDialect::Sqlite, $union->dialect);
        self::assertSame(['__qbu0___qbr0' => 4, '__qbu1_n' => 9], $union->getBindParams());
        self::assertStringContainsString("SELECT :__qbu1_n AS id --don't bind :unused\n)", (string)$union);
        $outer = ['existing' => null];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('dialect');
        try {
            QueryInterpolation::embedQuery($query, 'q_', $outer, 'mysql');
        } finally {
            self::assertSame(['existing' => null], $outer);
        }
    }

    /** @dataProvider incompleteQueries */
    public function testAnIncompleteQueryCannotCaptureAnOuterValueOrPartiallyChangeBindings(RawExpression $query): void
    {
        $bind = ['id' => 3];
        try {
            QueryInterpolation::embedQuery($query, 'sub_', $bind, 'sqlite');
            self::fail('Unexpected success');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('parameter', $error->getMessage());
            self::assertSame(['id' => 3], $bind);
        }
    }

    public static function incompleteQueries(): iterable
    {
        yield 'missing value' => [new RawExpression(':n + :id', ['n' => null])];
        yield 'outer key alone' => [new RawExpression(':id')];
        yield 'SQLite extended name' => [new RawExpression(':id::int', ['id' => 4])];
        yield 'repeated binding' => [new RawExpression(':id', ['id' => null, ':id' => 4])];
        yield 'position' => [new RawExpression(':id + ?2', ['id' => 4])];
    }

    public function testQueryBuilderConvertsPositionalInputsAndKeepsThePostgresOperator(): void
    {
        $bind = [];
        $query = Query::raw('SELECT ?::jsonb ?? ?', ['{}', 'k'], SqlDialect::PgSql);
        $sql = QueryInterpolation::embedQuery($query, 'q_', $bind, 'standard');
        self::assertSame('SELECT :q___qbr0::jsonb ?? :q___qbr1', $sql);
        self::assertSame(['q___qbr0' => '{}', 'q___qbr1' => 'k'], $bind);
    }

    public function testEmbeddedQueryKeepsQuotedNamesAndTerminatesTheTrailingComment(): void
    {
        $query = new RawExpression('SELECT [:id], :id, :sub_id -- :id', [':id' => null, 'sub_id' => 2]);
        $bind = ['id' => 3];
        $sql = QueryInterpolation::embedQuery($query, 'sub_', $bind, 'sqlite');
        self::assertSame("SELECT [:id], :sub_id, :sub_sub_id -- :id\n", $sql);
        self::assertSame(['id' => 3, 'sub_id' => null, 'sub_sub_id' => 2], $bind);
    }

    public function testInvalidBindingInALaterQueryLeavesTheOuterValuesIntact(): void
    {
        $bind = ['id' => 3];
        $values = [Query::raw('?', [1]), new RawExpression(':item.id', ['item.id' => 2])];
        try {
            QueryInterpolation::formatTextParams(['values' => $values], 'raw', $bind);
            self::fail('Expected an invalid subquery parameter');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('item.id', $e->getMessage());
            self::assertSame(['id' => 3], $bind);
        }
    }

    public function testDisabledSubstitutionRejectsNestedQueries(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Text substitution is disabled');
        QueryInterpolation::formatTextParams(['value' => Query::raw('?', [1])], 'none');
    }

    public function testQueryAndScalarUseOneSubstitutionPass(): void
    {
        $bind = ['id' => 9];
        $parts = QueryInterpolation::formatTextParams(
            ['column' => 'label', 'query' => new RawExpression('SELECT :id', ['id' => 3])],
            'raw',
            $bind,
        );
        self::assertSame(['column' => 'label', 'query' => 'SELECT :__text_0_0_id'], $parts);
        self::assertSame(['id' => 9, '__text_0_0_id' => 3], $bind);
    }

    public function testQueriesInAListDoNotShareKeys(): void
    {
        $bind = [];
        $parts = QueryInterpolation::formatTextParams([
            'values' => [Query::raw('?', [1]), Query::raw('?', [2])],
        ], 'raw', $bind);

        self::assertSame(['values' => ':__text_0_0___qbr0, :__text_0_1___qbr0'], $parts);
        self::assertSame(['__text_0_0___qbr0' => 1, '__text_0_1___qbr0' => 2], $bind);
    }

    public function testParameterizedQueriesRequireABindingDestination(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        QueryInterpolation::formatTextParams(['a' => Query::raw('?', [1])], 'raw');
    }

    public function testOnlyOneOptionalColonCanPrefixABindingName(): void
    {
        $bind = [];
        $this->expectException(\InvalidArgumentException::class);
        QueryInterpolation::embedQuery(new RawExpression(':id', ['::id' => 4]), 'sub_', $bind);
    }

    /** @dataProvider outerBindings */
    public function testConflictsLeaveTheOuterBindingsIntact(array $outer): void
    {
        $bind = $outer;
        try {
            QueryInterpolation::formatTextParams(['a' => new RawExpression(':id', ['id' => 1])], 'raw', $bind);
            self::fail('Expected a collision');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('collides', $e->getMessage());
            self::assertSame($outer, $bind);
        }
    }

    public static function outerBindings(): iterable
    {
        yield 'bare name' => [['__text_0_0_id' => 5]];
        yield 'PDO colon prefix' => [[':__text_0_0_id' => 7]];
        yield 'explicit NULL' => [[':__text_0_0_id' => null]];
    }
}
