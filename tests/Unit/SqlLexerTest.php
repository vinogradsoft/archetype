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

    public function testAQuoteAfterABackslashDependsOnTheDialectAndOnTheStringPrefix(): void
    {
        $path = <<<'SQL'
SELECT 'C:\' AS file, :id, "a\" AS label, :id
SQL;
        self::assertSame(['id', 'id'], iterator_to_array(SqlLexer::scan($path, 'paths', 'standard'), false));
        $escaped = <<<'SQL'
SELECT E'it\'s :hidden', e'what\'s :hidden', 'it''s :hidden', $body$':hidden'$body$, :real
SQL;
        self::assertSame(['real'], iterator_to_array(SqlLexer::scan($escaped, 'paths', 'standard'), false));
        $mysql = <<<'SQL'
SELECT 'it\'s :hidden', "a\" :hidden", 'a\\', :real
SQL;
        self::assertSame(['real'], iterator_to_array(SqlLexer::scan($mysql, 'paths', 'mysql'), false));
        $identifier = <<<'SQL'
SELECT some'c:\' AS label, :real
SQL;
        self::assertSame(['real'], iterator_to_array(SqlLexer::scan($identifier, 'paths', 'standard'), false));
    }
}
