<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Query\BindableQuery;
use Archetype\Query\RawExpression;
use PHPUnit\Framework\TestCase;

final class RawExpressionTest extends TestCase
{
    public function testImplementsBindableQuery(): void
    {
        $expr = new RawExpression('SELECT 1');
        $this->assertInstanceOf(BindableQuery::class, $expr);
        $this->assertInstanceOf(\Stringable::class, $expr);
    }

    public function testToStringReturnsSql(): void
    {
        $expr = new RawExpression('SELECT id FROM users WHERE status = :s');
        $this->assertSame('SELECT id FROM users WHERE status = :s', (string)$expr);
    }

    public function testGetBindParamsReturnsArray(): void
    {
        $expr = new RawExpression('SELECT 1 WHERE a = :a', ['a' => 'hello']);
        $this->assertSame(['a' => 'hello'], $expr->getBindParams());
    }

    public function testEmptyBind(): void
    {
        $expr = new RawExpression('SELECT 1');
        $this->assertSame([], $expr->getBindParams());
    }
}
