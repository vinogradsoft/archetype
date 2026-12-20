<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\SqlLexer;
use Archetype\Codegen\Runtime\SqlScan;
use PHPUnit\Framework\TestCase;

final class SqlLexerTest extends TestCase
{
    public function testOuterTokensRetainQualificationAndOperandPositions(): void
    {
        $sql = "SELECT s. /* метка */ offset, :scope.union, #{item.offset}, 'OR', 12 FROM t";
        self::assertSame([
            0 => 'SELECT', 7 => 'S', 8 => '.', strpos($sql, 'offset') => 'OFFSET',
            strpos($sql, ', :') => ',', strpos($sql, ':') => '?',
            strpos($sql, ', #') => ',', strpos($sql, '#') => '?',
            strpos($sql, ", '") => ',', strpos($sql, "'") => '?',
            strpos($sql, ', 12') => ',', strpos($sql, '12') => '?',
            strpos($sql, 'FROM') => 'FROM', strlen($sql) - 1 => 'T',
        ], iterator_to_array(SqlLexer::scan($sql, SqlScan::Tokens)));
    }

    public function testEachConsumerSeesOnlyTheTokensAtItsOwnDepth(): void
    {
        $sql = 'SELECT val_2, (SELECT :limit FROM child), :order FROM parent WHERE id = :item.id';
        self::assertSame(
            ['SELECT', 'VAL_2', ',', '(', ')', ',', '?', 'FROM', 'PARENT', 'WHERE', 'ID', '=', '?'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Tokens), false),
        );
        self::assertSame(
            ['SELECT', 'VAL_2', ',', '(', 'SELECT', ':limit', 'FROM', 'CHILD', ')', ',', ':order',
                'FROM', 'PARENT', 'WHERE', 'ID', '=', ':item.id'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Dml), false),
        );
        self::assertSame(
            ['limit', 'order', 'item.id'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Paths), false),
        );
        self::assertSame(
            [strpos($sql, ':limit') => 'limit', strpos($sql, ':order') => 'order', strpos($sql, ':item') => 'item'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Parameters)),
        );
    }

    public function testScanningAWordNeverConsumesANeighbouringLiteralOrComment(): void
    {
        $sql = <<<'SQL'
SELECT 'WHERE', $$FROM$$, "SELECT", field1/* ORDER BY */FROM t -- WHERE
WHERE name = :name
SQL;
        self::assertSame(
            ['SELECT', '?', ',', '?', ',', '"', ',', 'FIELD1', 'FROM', 'T', 'WHERE', 'NAME', '=', '?'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Tokens), false),
        );
        self::assertSame(
            ["'WHERE'", '$$FROM$$', '"SELECT"', '/* ORDER BY */', '-- WHERE'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Spans), false),
        );
    }

    public function testAQuoteAfterABackslashDependsOnTheDialectAndOnTheStringPrefix(): void
    {
        $path = <<<'SQL'
SELECT 'C:\' AS file, :id, "a\" AS label, :id
SQL;
        self::assertSame(['id', 'id'], iterator_to_array(SqlLexer::scan($path, SqlScan::Paths, 'standard'), false));
        $escaped = <<<'SQL'
SELECT E'it\'s :hidden', e'what\'s :hidden', 'it''s :hidden', $body$':hidden'$body$, :real
SQL;
        self::assertSame(['real'], iterator_to_array(SqlLexer::scan($escaped, SqlScan::Paths, 'standard'), false));
        $mysql = <<<'SQL'
SELECT 'it\'s :hidden', "a\" :hidden", 'a\\', :real
SQL;
        self::assertSame(['real'], iterator_to_array(SqlLexer::scan($mysql, SqlScan::Paths, 'mysql'), false));
        $identifier = <<<'SQL'
SELECT some'c:\' AS label, :real
SQL;
        self::assertSame(['real'], iterator_to_array(SqlLexer::scan($identifier, SqlScan::Paths, 'standard'), false));
    }
}
