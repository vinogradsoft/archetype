<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTestExpr;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Parser\SqlNodeBuilder;
use Archetype\Codegen\Parser\SqlTextProcessor;
use PHPUnit\Framework\TestCase;

final class SqlNodeBuilderStaticRenderTest extends TestCase
{
    private function builder(): SqlNodeBuilder
    {
        return new SqlNodeBuilder(
            [],
            static fn(string $text): SqlTextNode => new SqlTextNode(
                SqlTextProcessor::convertPlaceholders($text),
                SqlTextProcessor::extractParams($text),
                SqlTextProcessor::extractTextParams($text),
            ),
        );
    }

    public function testTextOnlyNodesRenderToString(): void
    {
        $nodes = [
            new SqlTextNode('SELECT * FROM users', [], []),
            new SqlTextNode(' WHERE id = :id', ['id'], []),
        ];

        $result = $this->builder()->tryRenderStaticSql($nodes);

        $this->assertSame('SELECT * FROM users WHERE id = :id', $result);
    }

    public function testWhereNodeRendersCorrectly(): void
    {
        $nodes = [
            new SqlTextNode('SELECT * FROM users ', [], []),
            new SqlWhereNode([
                new SqlTextNode(' AND status = :status', ['status'], []),
            ]),
        ];

        $result = $this->builder()->tryRenderStaticSql($nodes);

        $this->assertSame('SELECT * FROM users WHERE status = :status', $result);
    }

    public function testSetNodeRendersCorrectly(): void
    {
        $nodes = [
            new SqlTextNode('UPDATE users ', [], []),
            new SqlSetNode([
                new SqlTextNode(' name = :name,', ['name'], []),
            ]),
        ];

        $result = $this->builder()->tryRenderStaticSql($nodes);

        $this->assertSame('UPDATE users SET name = :name', $result);
    }

    public function testTrimNodeRendersCorrectly(): void
    {
        $nodes = [
            new SqlTextNode('SELECT * FROM users ', [], []),
            new SqlTrimNode(
                [new SqlTextNode(' x = 1 AND y = 2', [], [])],
                'WHERE',
                null,
                [],
                []
            ),
        ];

        $result = $this->builder()->tryRenderStaticSql($nodes);

        $this->assertSame('SELECT * FROM users WHERE x = 1 AND y = 2', $result);
    }

    public function testDynamicNodeReturnsNull(): void
    {
        $nodes = [
            new SqlTextNode('SELECT * FROM users', [], []),
            new SqlWhereNode([
                new SqlIfNode(
                    new SqlTestExpr('$name', ['name']),
                    [new SqlTextNode(' AND name = :name', ['name'], [])]
                ),
            ]),
        ];

        $result = $this->builder()->tryRenderStaticSql($nodes);

        $this->assertNull($result);
    }

    public function testEmptyNodesReturnEmptyString(): void
    {
        $result = $this->builder()->tryRenderStaticSql([]);

        $this->assertSame('', $result);
    }
}
