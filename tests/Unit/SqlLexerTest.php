<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\SqlLexer;
use PHPUnit\Framework\TestCase;

final class SqlLexerTest extends TestCase
{
    public function testEachConsumerSeesOnlyTheTokensAtItsOwnDepth(): void
    {
        $sql = 'SELECT val_2, (SELECT :limit FROM child), :order FROM parent WHERE id = :item.id';
        self::assertSame(
            ['SELECT', 'VAL_2', ',', '(', ')', ',', 'FROM', 'PARENT', 'WHERE', 'ID'],
            iterator_to_array(SqlLexer::scan($sql, 'tokens'), false),
        );
        self::assertSame(
            ['SELECT', 'VAL_2', ',', '(', 'SELECT', ':limit', 'FROM', 'CHILD', ')', ',', ':order',
                'FROM', 'PARENT', 'WHERE', 'ID', '=', ':item.id'],
            iterator_to_array(SqlLexer::scan($sql, 'dml'), false),
        );
        self::assertSame(
            ['limit', 'order', 'item.id'],
            iterator_to_array(SqlLexer::scan($sql, 'paths'), false),
        );
        self::assertSame(
            [strpos($sql, ':limit') => 'limit', strpos($sql, ':order') => 'order', strpos($sql, ':item') => 'item'],
            iterator_to_array(SqlLexer::scan($sql, 'parameters')),
        );
    }

    public function testScanningAWordNeverConsumesANeighbouringLiteralOrComment(): void
    {
        $sql = <<<'SQL'
SELECT 'WHERE', $$FROM$$, "SELECT", field1/* ORDER BY */FROM t -- WHERE
WHERE name = :name
SQL;
        self::assertSame(
            ['SELECT', ',', ',', '"', ',', 'FIELD1', 'FROM', 'T', 'WHERE', 'NAME'],
            iterator_to_array(SqlLexer::scan($sql, 'tokens'), false),
        );
        self::assertSame(
            ["'WHERE'", '$$FROM$$', '"SELECT"', '/* ORDER BY */', '-- WHERE'],
            iterator_to_array(SqlLexer::scan($sql, 'spans'), false),
        );
    }
}
