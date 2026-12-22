<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Tool\SeedTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

final class SeedToolSqlTest extends TestCase
{
    /** @dataProvider scripts */
    public function testSeedPreservesStatementContents(string $driver, string $sql, array $expected): void
    {
        $split = new \ReflectionMethod(SeedTool::class, 'splitSqlStatements');
        self::assertSame($expected, $split->invoke(new SeedTool(), $sql, $driver));
    }

    public static function scripts(): iterable
    {
        yield 'several statements without final semicolon' => [
            'pgsql', "SELECT 1; ; SELECT 'two;';\nSELECT 300; SELECT 4",
            ['SELECT 1', "SELECT 'two;'", 'SELECT 300', 'SELECT 4'],
        ];
        yield 'comment between tokens' => [
            'pgsql', "SELECT 1/* note ; */AS n; SELECT 2-- note\nAS m;",
            ['SELECT 1/* note ; */AS n', "SELECT 2-- note\nAS m"],
        ];
        yield 'PostgreSQL dollar string' => [
            'pgsql', ' SELECT $txt$a;b$txt$;SELECT $$;$$; ', ['SELECT $txt$a;b$txt$', 'SELECT $$;$$'],
        ];
        yield 'nested block in PostgreSQL' => [
            'pgsql', 'SELECT /* in /* nested */ ; */ 1;;-- ignored', ['SELECT /* in /* nested */ ; */ 1'],
        ];
        yield 'MySQL comment and arithmetic' => [
            'mysql', "SELECT 4--2; SELECT 'a;''b' AS x; # ignored ;\r\n", ['SELECT 4--2', "SELECT 'a;''b' AS x"],
        ];
        yield 'MySQL quoted identifier' => [
            'mysql', 'SELECT 1 AS `n;m`;', ['SELECT 1 AS `n;m`'],
        ];
        yield 'seed text has no mapper placeholders' => [
            'mysql', "SELECT 1; #{note; other;}\nSELECT 2;", ['SELECT 1', "#{note; other;}\nSELECT 2"],
        ];
        yield 'mapper markers are comments in scripts' => [
            'pgsql', '/*projection*/; /*groupBy*/; /*! note */; SELECT 1;', ['SELECT 1'],
        ];
        yield 'MySQL executable comments are statements' => [
            'mysql', '/*projection*/; /*! SELECT 1 */; SELECT 2;', ['/*! SELECT 1 */', 'SELECT 2'],
        ];
        yield 'comments and empty statements only' => ['mysql', " ;-- note ;\n;/* block */; # end", []];
    }

    public function testIncompleteScriptIsRejectedBeforeItsFirstStatementIsReturned(): void
    {
        $split = new \ReflectionMethod(SeedTool::class, 'splitSqlStatements');
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Unterminated SQL quote or comment at byte 17');
        $split->invoke(new SeedTool(), "SELECT 1; SELECT 'text; SELECT 3;", 'pgsql');
    }
}
