<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\SqlParameters;
use Archetype\Query\Query;
use Archetype\Query\RawExpression;
use PHPUnit\Framework\TestCase;

final class SqlBindableQueryTest extends TestCase
{
    public function testQueryAndScalarUseOneSubstitutionPass(): void
    {
        $bind = ['id' => 9];
        $sql = SqlParameters::replaceTextParams(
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
        $sql = SqlParameters::replaceTextParams('SELECT ${values}', [
            'values' => [Query::raw('?', [1]), Query::raw('?', [2])],
        ], 'raw', $bind);

        self::assertSame('SELECT :__text_0_0___qbr0, :__text_0_1___qbr0', $sql);
        self::assertSame(['__text_0_0___qbr0' => 1, '__text_0_1___qbr0' => 2], $bind);
    }

    public function testRepeatedTokenKeepsOneSetOfValues(): void
    {
        $bind = [];
        $sql = SqlParameters::replaceTextParams('SELECT ${a}, ${a}', ['a' => Query::raw('?', [1])], 'raw', $bind);
        self::assertSame('SELECT :__text_0_0___qbr0, :__text_0_0___qbr0', $sql);
        self::assertSame(['__text_0_0___qbr0' => 1], $bind);
    }

    public function testParameterizedQueriesRequireABindingDestination(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SqlParameters::replaceTextParams('SELECT ${a}', ['a' => Query::raw('?', [1])], 'raw');
    }

    public function testConflictsLeaveTheOuterBindingsIntact(): void
    {
        $bind = ['__text_0_0_id' => 5];
        try {
            SqlParameters::replaceTextParams('SELECT ${a}', ['a' => new RawExpression(':id', ['id' => 1])], 'raw', $bind);
            self::fail('Expected a collision');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('collides', $e->getMessage());
            self::assertSame(['__text_0_0_id' => 5], $bind);
        }
    }
}
