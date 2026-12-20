<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Query\Query;
use Archetype\Query\QueryInterpolation;
use Archetype\Query\RawExpression;
use PHPUnit\Framework\TestCase;

final class SqlBindableQueryTest extends TestCase
{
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
            QueryInterpolation::replaceTextParams('SELECT ${values}', ['values' => $values], 'raw', $bind);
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
        QueryInterpolation::replaceTextParams('SELECT ${value}', ['value' => Query::raw('?', [1])], 'none');
    }

    public function testQueryAndScalarUseOneSubstitutionPass(): void
    {
        $bind = ['id' => 9];
        $sql = QueryInterpolation::replaceTextParams(
            'SELECT ${column} FROM posts WHERE id = :id AND author IN (${query})',
            ['column' => 'label', 'query' => new RawExpression('SELECT :id', ['id' => 3])],
            'raw',
            $bind,
        );
        self::assertSame('SELECT label FROM posts WHERE id = :id AND author IN (SELECT :__text_0_0_id)', $sql);
        self::assertSame(['id' => 9, '__text_0_0_id' => 3], $bind);
    }

    public function testQueriesInAListDoNotShareKeys(): void
    {
        $bind = [];
        $sql = QueryInterpolation::replaceTextParams('SELECT ${values}', [
            'values' => [Query::raw('?', [1]), Query::raw('?', [2])],
        ], 'raw', $bind);

        self::assertSame('SELECT :__text_0_0___qbr0, :__text_0_1___qbr0', $sql);
        self::assertSame(['__text_0_0___qbr0' => 1, '__text_0_1___qbr0' => 2], $bind);
    }

    public function testRepeatedTokenKeepsOneSetOfValues(): void
    {
        $bind = [];
        $sql = QueryInterpolation::replaceTextParams('SELECT ${a}, ${a}', ['a' => Query::raw('?', [1])], 'raw', $bind);
        self::assertSame('SELECT :__text_0_0___qbr0, :__text_0_0___qbr0', $sql);
        self::assertSame(['__text_0_0___qbr0' => 1], $bind);
    }

    public function testParameterizedQueriesRequireABindingDestination(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        QueryInterpolation::replaceTextParams('SELECT ${a}', ['a' => Query::raw('?', [1])], 'raw');
    }

    public function testConflictsLeaveTheOuterBindingsIntact(): void
    {
        $bind = ['__text_0_0_id' => 5];
        try {
            QueryInterpolation::replaceTextParams('SELECT ${a}', ['a' => new RawExpression(':id', ['id' => 1])], 'raw', $bind);
            self::fail('Expected a collision');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('collides', $e->getMessage());
            self::assertSame(['__text_0_0_id' => 5], $bind);
        }
    }
}
