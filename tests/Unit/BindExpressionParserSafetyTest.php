<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\BindExpressionParser;
use Archetype\Codegen\Parser\MapperParseException;
use PHPUnit\Framework\TestCase;

final class BindExpressionParserSafetyTest extends TestCase
{
    public function testParsesNestedAllowedFunctions(): void
    {
        $parser = new BindExpressionParser();

        $expr = $parser->parse("upper(trim(username)) + '!'"); // + and . are both concat

        $this->assertSame("strtoupper(trim(\$username)) . '!'", $expr->getPhp());
        $this->assertSame(['username'], $expr->getParams());
    }

    public function testRejectsUnsupportedFunction(): void
    {
        $parser = new BindExpressionParser();

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Unsupported bind function');

        $parser->parse("system('id')");
    }
}
