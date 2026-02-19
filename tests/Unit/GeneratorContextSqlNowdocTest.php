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
