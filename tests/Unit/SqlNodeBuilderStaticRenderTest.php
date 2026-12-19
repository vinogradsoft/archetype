<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Analysis\SqlAlternatives;
use Archetype\Codegen\Analysis\SqlInputCollector;
use Archetype\Codegen\Analysis\SqlTemplate;
use Archetype\Codegen\Analysis\SqlTree;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhenNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\TestExpressionParser;
use PHPUnit\Framework\TestCase;

final class SqlNodeBuilderStaticRenderTest extends TestCase
{
    public function testStaticRenderPreservesSpacesInsideSplitQuotedText(): void
    {
        $sql = SqlTemplate::staticSql([
            new SqlTextNode("  SELECT  'a ", [], []),
            new SqlTextNode("  b'   AS  `c   d` ", [], []),
        ]);

        self::assertSame("SELECT 'a   b' AS `c   d`", $sql);
    }

    public function testTextOnlyNodesRenderToString(): void
    {
        $nodes = [
            new SqlTextNode('SELECT * FROM users', [], []),
            new SqlTextNode(' WHERE id = :id', ['id'], []),
        ];

        $result = SqlTemplate::staticSql($nodes);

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

        $result = SqlTemplate::staticSql($nodes);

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

        $result = SqlTemplate::staticSql($nodes);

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

        $result = SqlTemplate::staticSql($nodes);

        $this->assertSame('SELECT * FROM users WHERE x = 1 AND y = 2', $result);
    }

    public function testDynamicNodeReturnsNull(): void
    {
        $nodes = [
            new SqlTextNode('SELECT * FROM users', [], []),
            new SqlWhereNode([
                new SqlIfNode(
                    (new TestExpressionParser())->parse('name'),
                    [new SqlTextNode(' AND name = :name', ['name'], [])]
                ),
            ]),
        ];

        $result = SqlTemplate::staticSql($nodes);

        $this->assertNull($result);
    }

    public function testValidationKeepsAllAlternativesWithoutMakingTheQueryStatic(): void
    {
        $nodes = [
            new SqlTextNode('SELECT id FROM users', []),
            new SqlWhereNode([new SqlChooseNode([
                new SqlWhenNode((new TestExpressionParser())->parse('byName'), [
                    new SqlTrimNode([new SqlTextNode(' AND name = :name', ['name'])], 'WHERE', null, ['AND'], []),
                ]),
            ], [
                new SqlTextNode('id IN ', []),
                new SqlForeachNode('ids', 'item', null, '(', ')', ',', 'sql', new SqlTextNode('(NULL)', []), [
                    new SqlTextNode(':item', ['item']),
                ]),
            ])]),
        ];

        self::assertNull(SqlTemplate::staticSql($nodes));
        self::assertSame(
            'SELECT id FROM users WHERE name = :name id IN (:item) (NULL)',
            trim(preg_replace('/\s+/', ' ', SqlTemplate::forValidation($nodes))),
        );
        $inputs = SqlInputCollector::collect($nodes);
        self::assertSame(['name'], $inputs['params']);
        self::assertSame(['byName'], $inputs['testParams']);
        self::assertSame(['ids' => ['item' => null]], $inputs['foreachCollections']);
    }

    public function testAnUnknownNestedNodeCannotDisappearDuringValidation(): void
    {
        $nodes = [new SqlWhereNode([new class implements SqlNode {}])];
        foreach ([SqlTemplate::forValidation(...), SqlInputCollector::collect(...), SqlAlternatives::expand(...)] as $operation) {
            try {
                $operation($nodes);
                self::fail('Silently ignored an unsupported SQL node');
            } catch (MappingException $error) {
                self::assertStringContainsString('Unsupported SQL node', $error->getMessage());
            }
        }
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unsupported SQL node');
        iterator_to_array(SqlTree::textNodes($nodes), false);
    }

    public function testAnalysisStopsBeforeExpandingMoreThan32Alternatives(): void
    {
        $nodes = [];
        $parser = new TestExpressionParser();
        foreach (range(1, 6) as $i) {
            $nodes[] = new SqlIfNode($parser->parse('flag' . $i), [new SqlTextNode(" AND x = {$i}", [])]);
        }

        self::assertCount(32, SqlAlternatives::expand(array_slice($nodes, 0, 5)));
        self::assertNull(SqlAlternatives::expand($nodes));
        self::assertCount(6, iterator_to_array(SqlTree::textNodes($nodes), false));
        self::assertStringContainsString('x = 6', SqlTemplate::forValidation($nodes));
    }

    public function testEmptyNodesReturnEmptyString(): void
    {
        $result = SqlTemplate::staticSql([]);

        $this->assertSame('', $result);
    }
}
