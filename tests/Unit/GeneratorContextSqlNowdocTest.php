<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratorContext;
use PHPUnit\Framework\TestCase;

final class GeneratorContextSqlNowdocTest extends TestCase
{
    public function testRenderSqlNowdocRendersValidPhpString(): void
    {
        $ctx = new GeneratorContext();

        $sql = 'SELECT 1';
        $expr = $ctx->renderSqlNowdoc($sql);

        /** @var string $out */
        $out = eval('$v = ' . $expr . '; return $v;');

        $this->assertSame('SELECT 1', $out);
    }

    public static function literalBodies(): iterable
    {
        yield 'SQL identifier' => ["SELECT\nSQL AS value FROM entries"];
        yield 'indented marker' => ["SELECT 'first line\n  SQL\nlast line'"];
        yield 'punctuation' => ["SELECT 'line one\nSQL, line two'"];
        yield 'carriage return' => ["SELECT 'row\rSQL!'"];
        yield 'final CR' => ["SELECT 1\r"];
        yield 'label prefix' => ["SELECT\nSQL_type FROM entries"];
    }

    /** @dataProvider literalBodies */
    public function testGeneratedStringPreservesCompleteSql(string $sql): void
    {
        $expr = (new GeneratorContext())->renderSqlNowdoc($sql);
        self::assertSame($sql, eval('return ' . $expr . ';'));
    }

    public function testRenderSqlNowdocAvoidsDelimiterCollision(): void
    {
        $ctx = new GeneratorContext();

        $sql = "SELECT 1\nSQL\nSELECT 2";
        $expr = $ctx->renderSqlNowdoc($sql);

        /** @var string $out */
        $out = eval('$v = ' . $expr . '; return $v;');

        $this->assertSame("SELECT 1\nSQL\nSELECT 2", $out);
    }
}
